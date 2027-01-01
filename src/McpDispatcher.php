<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Closure;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Mcp\Exception\ElicitationInterrupt;
use Kinetis\McpProtocol\Exception\RequestCancelledException;
use Kinetis\Validation\Constraint;
use Kinetis\Validation\Exception\JsonSchemaException;
use Kinetis\Validation\Exception\UnsupportedDtoDefinitionException;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Validation\Hydrator;
use Kinetis\Validation\InputSource;
use Kinetis\Validation\JsonObject;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use Throwable;
use ReflectionNamedType;

/**
 * Resolves a tool/resource method's parameters and invokes it, the MCP
 * analogue of Kinetis\Http\Dispatcher. Simpler than the HTTP version
 * because there's no #[Body]/#[Query]/path-parameter distinction to make:
 * an MCP tool call's arguments are always one flat named object, so every
 * parameter is resolved from it the same way, except a ProgressReporter-
 * or Elicitation-typed parameter, which is always injected directly rather
 * than looked up in the arguments object.
 *
 * That arguments object is closed: every key the call carries must name a
 * client-facing parameter of the method, and one that does not is a
 * violation on its own path rather than a silently discarded key. An
 * injected ProgressReporter or Elicitation parameter is never one of those
 * names. Every
 * argument failure a call has (unknown, missing, wrong-typed, or refused
 * by a rule) is collected and reported together, so an agent correcting a
 * call sees all of it at once. A resource has no client argument object,
 * and an already-constructed DTO instance handed straight to a parameter
 * has no member map to close.
 *
 * $bindingPlans/$hydrationPlans are an optional seam for supplying those
 * plans ready-made instead of reflecting them fresh on every call; nothing
 * fills them today, and a tool/resource or DTO absent from either map falls
 * back to live reflection transparently. No method bound here may declare
 * a composite type: derivePlan() refuses one in the same vocabulary a
 * tool's schema generation refuses it at registration, so a plan can never
 * bind as mixed what registration would not admit.
 *
 * A tool call's arguments arrive as one decoded JSON object, so every
 * value they carry is written in InputSource::Json, the same vocabulary
 * an HTTP JSON body is written in, and the one the tool's own published
 * inputSchema promises.
 *
 * @phpstan-import-type HydrationPlan from Hydrator
 * @phpstan-type McpBindingPlanParameter array{
 *     name: string,
 *     isProgressReporter: bool,
 *     isElicitation: bool,
 *     dtoClass: ?string,
 *     scalarType: ?string,
 *     objectMap: bool,
 *     keepObjects: bool,
 *     hasDefault: bool,
 *     defaultValue: mixed,
 *     allowsNull: bool,
 *     constraints: list<array{class: class-string<Constraint>, args: array<int|string, mixed>}>,
 * }
 */
final class McpDispatcher
{
    public function __construct(
        private readonly ContainerInterface $container,
        /** @var array<string, list<McpBindingPlanParameter>> */
        private readonly array $bindingPlans = [],
        /** @var array<string, HydrationPlan> */
        private readonly array $hydrationPlans = [],
    ) {}

    /**
     * $scope, when given, is the per-message scope the transport created
     * for this one call; the controller and its dependencies resolve
     * from it instead of the constructor's container, which is how a
     * tool injecting RequestScope receives the live scope of its own
     * call rather than a disconnected autowired one. Omitted, the
     * constructor's container is used, which is not per-message-scoped.
     *
     * $elicitation carries the call's answers; omitted, the call has none,
     * so a tool that elicits stops with ElicitationInterrupt.
     *
     * The tool's span ends without a failure when the call stops because
     * the client cancelled it or because it is waiting for the user: the
     * server did not fail in either case. $stops tells the caller's own
     * stops apart the same way: a task runner's, whose wait for an answer
     * or cancellation is thrown through the tool by its elicit() or its
     * progress report.
     *
     * @param array<array-key, mixed> $arguments
     * @param (Closure(Throwable): bool)|null $stops whether a throwable
     *        leaving the tool is the caller stopping the call
     * @throws ValidationException
     */
    public function callTool(
        ToolDefinition $tool,
        array $arguments,
        ?ProgressReporter $progress = null,
        ?ContainerInterface $scope = null,
        ?Elicitation $elicitation = null,
        ?Closure $stops = null,
    ): mixed {
        /** @var object $controller */
        $controller = ($scope ?? $this->container)->get($tool->controllerClass);
        $key = "{$tool->controllerClass}::{$tool->controllerMethod}";
        $plan = $this->bindingPlans[$key]
            ?? self::derivePlan(new ReflectionMethod($controller, $tool->controllerMethod));

        $resolved = $this->resolveFromPlan($plan, $arguments, $progress, $elicitation);

        $telemetry = Telemetry::global();
        $token = $telemetry->toolCallStarted($tool->name);

        try {
            // McpRegistry only ever registers public methods, same
            // reflection-free-invocation guarantee Dispatcher relies on.
            $result = $controller->{$tool->controllerMethod}(...$resolved); // @phpstan-ignore method.dynamicName
            $telemetry->toolCallEnded($token, null);

            return $result;
        } catch (Throwable $e) {
            $stopped = $e instanceof RequestCancelledException
                || $e instanceof ElicitationInterrupt
                || ($stops !== null && $stops($e));
            $telemetry->toolCallEnded($token, $stopped ? null : $e);

            throw $e;
        }
    }

    /**
     * Binds $arguments as callTool() would, without resolving the tool's
     * controller or invoking it: what a task checks before it is started.
     *
     * @param array<array-key, mixed> $arguments
     * @throws ValidationException
     */
    public function validateArguments(ToolDefinition $tool, array $arguments): void
    {
        $key = "{$tool->controllerClass}::{$tool->controllerMethod}";
        $plan = $this->bindingPlans[$key]
            ?? self::derivePlan(new ReflectionMethod($tool->controllerClass, $tool->controllerMethod));

        $this->resolveFromPlan($plan, $arguments, null, null);
    }

    /**
     * $scope: see callTool().
     */
    public function readResource(ResourceDefinition $resource, ?ContainerInterface $scope = null): mixed
    {
        /** @var object $controller */
        $controller = ($scope ?? $this->container)->get($resource->controllerClass);
        $key = "{$resource->controllerClass}::{$resource->controllerMethod}";
        $plan = $this->bindingPlans[$key]
            ?? self::derivePlan(new ReflectionMethod($controller, $resource->controllerMethod));

        $resolved = $this->resolveFromPlan($plan, [], null, null);

        $token = Telemetry::global()->resourceReadStarted($resource->uri);

        try {
            // McpRegistry only ever registers public methods.
            return $controller->{$resource->controllerMethod}(...$resolved); // @phpstan-ignore method.dynamicName
        } finally {
            Telemetry::global()->resourceReadEnded($token);
        }
    }

    /**
     * Pure reflection -> plan; no call-time arguments involved. Used by the
     * live per-call fallback above, whenever no compiled plan exists for
     * this tool/resource.
     *
     * A composite type (an intersection, or any union) is refused here in
     * the same vocabulary McpRegistry's schema generation refuses it in: a
     * tool argument is one flat value with one wire shape, and a plan
     * binding it would otherwise treat it as mixed, so the two derivation
     * paths would disagree about what the method may declare.
     *
     * A ProgressReporter- or Elicitation-typed parameter is tagged rather
     * than omitted: were
     * it absent from the plan entirely, resolving it would still need a
     * live getParameters() call to rediscover its name on every call to any
     * progress-reporting tool, reintroducing exactly the per-call reflection
     * cost this exists to remove.
     *
     * `objectMap` and `keepObjects` are Hydrator::objectMap()'s answer,
     * the same one the tool's inputSchema is published from, so an
     * #[ObjectMap] argument binds as the JSON object its schema
     * advertises, with nested objects kept as stdClass when the
     * attribute asks for it, and a declaration Hydrator refuses is
     * refused here in the same words.
     *
     * @return list<McpBindingPlanParameter>
     * @throws JsonSchemaException
     * @throws UnsupportedDtoDefinitionException
     */
    public static function derivePlan(ReflectionMethod $method): array
    {
        $plan = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type !== null && !$type instanceof ReflectionNamedType) {
                throw JsonSchemaException::compositeType($parameter->getName());
            }

            $isProgressReporter = $type !== null && $type->getName() === ProgressReporter::class;
            $isElicitation = $type !== null && $type->getName() === Elicitation::class;
            $hasDefault = $parameter->isDefaultValueAvailable();
            $objectMap = Hydrator::objectMap($parameter, $type);

            $plan[] = [
                'name' => $parameter->getName(),
                'isProgressReporter' => $isProgressReporter,
                'isElicitation' => $isElicitation,
                'dtoClass' => $type !== null && !$type->isBuiltin() && !$isProgressReporter && !$isElicitation
                    ? $type->getName()
                    : null,
                'scalarType' => $type !== null && $type->isBuiltin() ? $type->getName() : null,
                'objectMap' => $objectMap !== null,
                'keepObjects' => $objectMap !== null && $objectMap->keepObjects,
                'hasDefault' => $hasDefault,
                'defaultValue' => $hasDefault ? $parameter->getDefaultValue() : null,
                // An untyped parameter accepts anything, null included.
                'allowsNull' => $type === null || $type->allowsNull(),
                // Only meaningful for a scalar or object-map argument;
                // a DTO-typed one carries its own fields' rules inside
                // its hydration plan, exactly as an HTTP #[Body]
                // parameter does.
                'constraints' => Hydrator::collectConstraints($parameter),
            ];
        }

        return $plan;
    }

    /**
     * The one resolution algorithm both the live and compiled paths share;
     * the only difference between them is how $plan was obtained.
     *
     * @param list<McpBindingPlanParameter> $plan
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     * @throws ValidationException
     */
    private function resolveFromPlan(array $plan, array $arguments, ?ProgressReporter $progress, ?Elicitation $elicitation): array
    {
        $resolved = [];
        $violations = [];
        $client = [];

        foreach ($plan as $param) {
            $name = $param['name'];

            if ($param['isProgressReporter']) {
                // Injected by the server, so it is not a name the client
                // may send, and never counted as one when the arguments
                // object is closed below.
                $resolved[$name] = $progress ?? new ProgressReporter(null);
                continue;
            }

            if ($param['isElicitation']) {
                $resolved[$name] = $elicitation ?? new Elicitation();
                continue;
            }

            $client[$name] = true;

            if (array_key_exists($name, $arguments)) {
                try {
                    $resolved[$name] = $this->resolveValueFromPlan($arguments[$name], $param);
                } catch (ValidationException $e) {
                    $violations = [...$violations, ...$e->violations];
                }

                continue;
            }

            if ($param['hasDefault']) {
                $resolved[$name] = $param['defaultValue'];
                continue;
            }

            // An argument the call had to carry and did not is invalid
            // client input, not a server fault: it reports as the same
            // `required` violation an absent #[Body] DTO member and an
            // absent #[Query] parameter report, in the same envelope the
            // tool's other argument failures use, so an agent can see
            // what to send next.
            $violations[] = Hydrator::requiredViolation([$name]);
        }

        // The arguments object is closed for the same reason a JSON DTO
        // object is: the tool's published inputSchema says
        // `additionalProperties: false`, and an argument the method has no
        // parameter for is one the agent believes it is passing and the
        // tool will never read. Reported in the call's own order, after
        // the parameters' own failures, and in the same envelope: one
        // response tells an agent everything it got wrong, rather than
        // one mistake per round trip.
        foreach (array_keys($arguments) as $name) {
            if (!isset($client[$name])) {
                $violations[] = Hydrator::unexpectedFieldViolation([$name]);
            }
        }

        if ($violations !== []) {
            throw ValidationException::fromViolations($violations);
        }

        return $resolved;
    }

    /**
     * A scalar argument enters Hydrator::resolveScalar(), the one path a
     * #[Body] DTO field and a #[Query]/path parameter also take: null
     * handling, the declared-type check, the cast and the parameter's
     * own constraint attributes are the same code producing the same
     * violations, so a wrong-shaped argument carries the identical path,
     * code and message it would carry over HTTP, and a
     * #[GreaterThan]/#[In] a tool's inputSchema publishes is a rule the
     * call is actually checked against. An #[ObjectMap] argument enters
     * Hydrator::resolveObjectMap() instead, the path a #[Body] DTO's
     * #[ObjectMap] field takes, so it binds only a real JSON object and
     * reaches the method as an array of its members.
     *
     * A DTO-typed argument takes the branch below, which answers the
     * same questions in the same order for an object-shaped value: null
     * first, then the shape. Every answer either binds a value or is a
     * violation; nothing this method returns can fail the controller's
     * own signature.
     *
     * @param McpBindingPlanParameter $param
     * @throws ValidationException
     */
    private function resolveValueFromPlan(mixed $value, array $param): mixed
    {
        if ($param['dtoClass'] !== null) {
            /** @var class-string $dtoClass */
            $dtoClass = $param['dtoClass'];

            // Null is decided before any shape is examined, exactly as
            // Hydrator does for a #[Body] DTO field: a nullable
            // parameter takes null as its value, and a non-nullable one
            // reports the same `null_not_allowed` violation rather than
            // handing the controller a null its signature refuses and
            // letting a raw TypeError stand in for the answer.
            if ($value === null) {
                if ($param['allowsNull']) {
                    return null;
                }

                throw ValidationException::fromViolations([
                    Hydrator::nullNotAllowedViolation([$param['name']]),
                ]);
            }

            // An already-constructed instance is taken as given, the
            // same value a class-typed #[Body] field accepts.
            if ($value instanceof $dtoClass) {
                return $value;
            }

            // A DTO-typed tool argument's own real value (a genuine JSON
            // object) arrives marked as a JsonObject once McpServer's own
            // JsonTree::convert() step is in the picture (see its own
            // docblock); unwrapped here so the existing is_array()
            // recursion below still applies unchanged.
            if ($value instanceof JsonObject) {
                $value = $value->toArray();
            }

            if (is_array($value)) {
                /** @var array<array-key, mixed> $value decoded from a JSON object or a JSON list, passed to Hydrator unchanged */
                return Hydrator::hydrate($dtoClass, $value, $this->hydrationPlans[$dtoClass] ?? null, InputSource::Json);
            }

            // Anything else is a value this parameter cannot be given:
            // an object of some other class no JSON document could have
            // carried, or a scalar where the tool's inputSchema declares
            // an object.
            throw ValidationException::fromViolations([
                is_object($value)
                    ? Hydrator::notAnInstanceViolation([$param['name']], $dtoClass)
                    : Hydrator::objectExpectedViolation([$param['name']], $value),
            ]);
        }

        [$resolved, $violations] = $param['objectMap']
            ? Hydrator::resolveObjectMap([$param['name']], $value, $param['allowsNull'], $param['keepObjects'], $param['constraints'])
            : Hydrator::resolveScalar(
                InputSource::Json,
                [$param['name']],
                $value,
                $param['scalarType'],
                $param['allowsNull'],
                $param['constraints'],
            );

        if ($violations !== []) {
            throw ValidationException::fromViolations($violations);
        }

        return $resolved;
    }
}
