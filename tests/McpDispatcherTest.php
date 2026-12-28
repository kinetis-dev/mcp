<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests;

use Kinetis\Container\AppScope;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\McpProtocol\ProgressEmitter;
use Kinetis\Mcp\Tests\Fixtures\AccountController;
use Kinetis\Mcp\Tests\Fixtures\ConstrainedArgumentToolController;
use Kinetis\Mcp\Tests\Fixtures\NullableDtoArgumentToolController;
use Kinetis\Mcp\Tests\Fixtures\NullableFieldsToolController;
use Kinetis\Mcp\Tests\Fixtures\KeptObjectMapToolController;
use Kinetis\Mcp\Tests\Fixtures\ObjectMapArgumentToolController;
use Kinetis\Mcp\Tests\Fixtures\ObjectMapListOfToolController;
use Kinetis\Mcp\Tests\Fixtures\ObjectMapOnAStringToolController;
use Kinetis\Mcp\Tests\Fixtures\ProgressReportingController;
use Kinetis\Mcp\Tests\Fixtures\UnionArgumentToolController;
use Kinetis\Mcp\ToolDefinition;
use Kinetis\Validation\Exception\JsonSchemaException;
use Kinetis\Validation\Exception\UnsupportedDtoDefinitionException;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Validation\JsonObject;
use Kinetis\Validation\JsonTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpDispatcherTest extends TestCase
{
    private function registry(): McpRegistry
    {
        $registry = new McpRegistry();
        $registry->register(AccountController::class);

        return $registry;
    }

    private function dispatcher(): McpDispatcher
    {
        $app = new AppScope();
        $app->boot();

        return new McpDispatcher($app);
    }

    public function test_calls_a_tool_with_scalar_arguments(): void
    {
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        $result = $this->dispatcher()->callTool($tool, ['userId' => 42]);

        self::assertSame(['userId' => 42, 'status' => 'active'], $result);
    }

    /**
     * A tool call's arguments are a decoded JSON object, and the tool's
     * own published inputSchema says `{"type": "integer"}` for this one,
     * so the numeric string an untyped source might send is a violation
     * rather than a value quietly cast behind the schema's back.
     */
    public function test_a_numeric_string_does_not_satisfy_an_integer_argument(): void
    {
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['userId' => '42']);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame(['userId'], $e->violations[0]->path);
            self::assertSame('type_mismatch', $e->violations[0]->code);
            self::assertSame('integer', $e->violations[0]->parameters['expected']);
        }
    }

    public function test_calls_a_tool_with_a_dto_argument_and_validates_it(): void
    {
        $tool = $this->registry()->findTool('create_user');
        self::assertNotNull($tool);

        $result = $this->dispatcher()->callTool($tool, ['data' => ['name' => 'Alon', 'email' => 'alon@example.com']]);

        self::assertSame(['name' => 'Alon', 'email' => 'alon@example.com'], $result);
    }

    public function test_invalid_dto_argument_throws_a_validation_exception(): void
    {
        $tool = $this->registry()->findTool('create_user');
        self::assertNotNull($tool);

        $this->expectException(ValidationException::class);
        $this->dispatcher()->callTool($tool, ['data' => ['name' => 'Al', 'email' => 'not-an-email']]);
    }

    public function test_a_non_numeric_scalar_tool_argument_throws_a_validation_exception(): void
    {
        // Same declared-type-mismatch policy applied to #[Body]/#[Query]:
        // an MCP tool argument's JSON value is exactly as typed as a
        // request body, so it gets the identical check.
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['userId' => 'not-a-number']);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('userId', $e->grouped());
        }
    }

    public function test_a_scalar_argument_for_a_dto_typed_tool_parameter_throws_a_validation_exception(): void
    {
        $tool = $this->registry()->findTool('create_user');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['data' => 'not-an-object']);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('data', $e->grouped());
        }
    }

    // KINETIS-75: a real tools/call must accept/reject exactly what the
    // tool's own inputSchema (see McpRegistryTest) declares.

    private function nullableFieldsTool(): ToolDefinition
    {
        $registry = new McpRegistry();
        $registry->register(NullableFieldsToolController::class);
        $tool = $registry->findTool('nullable_fields');
        self::assertNotNull($tool);

        return $tool;
    }

    public function test_a_defaultless_nullable_nested_field_rejects_omission(): void
    {
        $tool = $this->nullableFieldsTool();

        try {
            $this->dispatcher()->callTool($tool, ['data' => []]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            // Not "data.requiredNullable": callTool()'s own 'data' param is
            // the top-level DTO itself here, hydrated directly via
            // Hydrator::hydrate(); a parent segment is prefixed onto a
            // violation's path only when a DTO is nested *inside*
            // another one, which this fixture's own single top-level DTO
            // argument never is.
            self::assertSame(['is required.'], $e->grouped()['requiredNullable']);
        }
    }

    public function test_a_defaultless_nullable_nested_field_accepts_an_explicit_null(): void
    {
        $tool = $this->nullableFieldsTool();

        $result = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => null]]);

        self::assertSame(
            ['requiredNullable' => null, 'optionalNullable' => null, 'optionalItem' => null, 'optionalItems' => null],
            $result,
        );
    }

    public function test_a_defaulted_nullable_scalar_accepts_both_omission_and_an_explicit_null(): void
    {
        $tool = $this->nullableFieldsTool();

        $omitted = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => 'x']]);
        $explicitNull = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => 'x', 'optionalNullable' => null]]);

        self::assertNull($omitted['optionalNullable']);
        self::assertNull($explicitNull['optionalNullable']);
    }

    public function test_a_nullable_nested_dto_accepts_both_omission_and_an_explicit_null(): void
    {
        $tool = $this->nullableFieldsTool();

        $omitted = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => 'x']]);
        $explicitNull = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => 'x', 'optionalItem' => null]]);
        $present = $this->dispatcher()->callTool($tool, [
            'data' => ['requiredNullable' => 'x', 'optionalItem' => ['product' => 'widget', 'quantity' => 3]],
        ]);

        self::assertNull($omitted['optionalItem']);
        self::assertNull($explicitNull['optionalItem']);
        self::assertSame(3, $present['optionalItem']);
    }

    public function test_a_nullable_list_of_field_accepts_both_omission_and_an_explicit_null(): void
    {
        $tool = $this->nullableFieldsTool();

        $omitted = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => 'x']]);
        $explicitNull = $this->dispatcher()->callTool($tool, ['data' => ['requiredNullable' => 'x', 'optionalItems' => null]]);
        $present = $this->dispatcher()->callTool($tool, [
            'data' => [
                'requiredNullable' => 'x',
                'optionalItems' => [['product' => 'a', 'quantity' => 1], ['product' => 'b', 'quantity' => 2]],
            ],
        ]);

        self::assertNull($omitted['optionalItems']);
        self::assertNull($explicitNull['optionalItems']);
        self::assertSame(2, $present['optionalItems']);
    }

    public function test_reads_a_resource(): void
    {
        $resource = $this->registry()->findResource('kinetis://status');
        self::assertNotNull($resource);

        self::assertSame('ok', $this->dispatcher()->readResource($resource));
    }

    public function test_a_progress_reporter_typed_parameter_is_injected_directly_not_from_arguments(): void
    {
        $registry = new McpRegistry();
        $registry->register(ProgressReportingController::class);
        $tool = $registry->findTool('count_to_three');
        self::assertNotNull($tool);

        $captured = [];
        $progress = new ProgressReporter(new ProgressEmitter(
            static function (array $notification) use (&$captured): void {
                $captured[] = $notification;
            },
            'tok',
        ));

        $result = $this->dispatcher()->callTool($tool, [], $progress);

        self::assertSame(['done' => true], $result);
        self::assertCount(3, $captured);
    }

    public function test_a_progress_reporter_typed_parameter_defaults_to_a_no_op_reporter(): void
    {
        $registry = new McpRegistry();
        $registry->register(ProgressReportingController::class);
        $tool = $registry->findTool('count_to_three');
        self::assertNotNull($tool);

        $result = $this->dispatcher()->callTool($tool, []);

        self::assertSame(['done' => true], $result);
    }

    /**
     * A constraint attribute on a scalar tool argument is a rule the
     * tool's own inputSchema already publishes (`exclusiveMinimum`,
     * `enum`), so the call is checked against it: the same rule, the
     * same violation, as the identical attribute on an HTTP #[Query]
     * parameter.
     */
    public function test_a_constraint_on_a_scalar_argument_is_enforced(): void
    {
        $registry = new McpRegistry();
        $registry->register(ConstrainedArgumentToolController::class);
        $tool = $registry->findTool('list_page');
        self::assertNotNull($tool);

        self::assertSame(
            ['page' => 2, 'direction' => 'desc'],
            $this->dispatcher()->callTool($tool, ['page' => 2, 'direction' => 'desc']),
        );

        // Each argument is resolved and reported on its own, the way
        // this dispatcher has always reported a wrong-shaped one.
        foreach ([['page' => 0], ['direction' => 'sideways']] as $index => $override) {
            try {
                $this->dispatcher()->callTool($tool, [...['page' => 2, 'direction' => 'asc'], ...$override]);
                self::fail('Expected a ValidationException.');
            } catch (ValidationException $e) {
                self::assertCount(1, $e->violations);
                self::assertSame([array_key_first($override)], $e->violations[0]->path);
                self::assertSame(['greater_than', 'in'][$index], $e->violations[0]->code);
            }
        }
    }

    /**
     * An explicitly-null argument for a parameter whose declared type
     * refuses null is a violation carrying the same code a #[Body] field
     * gets, never a raw TypeError at invocation.
     */
    public function test_an_explicit_null_for_a_non_nullable_argument_is_a_validation_error(): void
    {
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['userId' => null]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(['userId'], $e->violations[0]->path);
            self::assertSame('null_not_allowed', $e->violations[0]->code);
        }
    }

    /**
     * An argument the call had to carry and did not is invalid client
     * input, reported in the same structured vocabulary every other
     * argument failure uses (the same `required` violation an absent
     * #[Body] member and an absent #[Query] parameter produce) rather
     * than as a server-side failure the client cannot act on.
     */
    public function test_an_absent_defaultless_argument_is_a_required_violation(): void
    {
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, []);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame(['userId'], $e->violations[0]->path);
            self::assertSame('required', $e->violations[0]->code);
            self::assertSame('is required.', $e->violations[0]->message);
        }
    }

    /**
     * Null is decided by the declared type, before any shape is
     * examined: a DTO-typed argument that accepts null takes it as its
     * value, and no hydration is attempted for a value there is nothing
     * to hydrate.
     */
    public function test_a_nullable_dto_typed_argument_accepts_an_explicit_null(): void
    {
        $registry = new McpRegistry();
        $registry->register(NullableDtoArgumentToolController::class);
        $tool = $registry->findTool('update_user');
        self::assertNotNull($tool);

        self::assertSame(['name' => null], $this->dispatcher()->callTool($tool, ['data' => null]));
        self::assertSame(
            ['name' => 'Alon'],
            $this->dispatcher()->callTool($tool, ['data' => ['name' => 'Alon', 'email' => 'alon@example.com']]),
        );
    }

    /**
     * The other half of that decision: a DTO-typed argument whose
     * declared type refuses null reports the same `null_not_allowed`
     * violation a scalar argument and a #[Body] field report, never
     * passing the null through to the controller as a TypeError.
     */
    public function test_an_explicit_null_for_a_non_nullable_dto_argument_is_a_validation_error(): void
    {
        $tool = $this->registry()->findTool('create_user');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['data' => null]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame(['data'], $e->violations[0]->path);
            self::assertSame('null_not_allowed', $e->violations[0]->code);
            self::assertSame('must not be null.', $e->violations[0]->message);
        }
    }

    public function test_derive_plan_tags_a_scalar_a_dto_and_a_progress_reporter_parameter_correctly(): void
    {
        $tool = $this->registry()->findTool('create_user');
        self::assertNotNull($tool);

        $app = new AppScope();
        $app->boot();
        $controller = $app->get($tool->controllerClass);
        $plan = McpDispatcher::derivePlan(new \ReflectionMethod($controller, $tool->controllerMethod));

        self::assertSame('data', $plan[0]['name']);
        self::assertNotNull($plan[0]['dtoClass']);
        self::assertFalse($plan[0]['isProgressReporter']);

        $progressRegistry = new McpRegistry();
        $progressRegistry->register(ProgressReportingController::class);
        $countToThree = $progressRegistry->findTool('count_to_three');
        self::assertNotNull($countToThree);
        $progressController = $app->get($countToThree->controllerClass);
        $progressPlan = McpDispatcher::derivePlan(new \ReflectionMethod($progressController, $countToThree->controllerMethod));

        self::assertTrue($progressPlan[0]['isProgressReporter']);
        self::assertNull($progressPlan[0]['dtoClass']);
    }

    /**
     * Registration refuses this tool's schema, but a plan is derived
     * from the method itself, so binding has to refuse the same
     * declaration rather than treating an argument with no single wire
     * shape as mixed.
     */
    public function test_derive_plan_rejects_a_composite_argument_type(): void
    {
        $this->expectException(JsonSchemaException::class);
        $this->expectExceptionMessage('union or intersection type');

        McpDispatcher::derivePlan(new \ReflectionMethod(UnionArgumentToolController::class, 'run'));
    }

    public function test_a_hand_built_plan_resolves_arguments_identically_to_the_live_path(): void
    {
        $app = new AppScope();
        $app->boot();

        $plan = [[
            'name' => 'userId',
            'isProgressReporter' => false,
            'isElicitation' => false,
            'dtoClass' => null,
            'scalarType' => 'int',
            'objectMap' => false,
            'keepObjects' => false,
            'hasDefault' => false,
            'defaultValue' => null,
            'allowsNull' => false,
            'constraints' => [],
        ]];

        $dispatcher = new McpDispatcher($app, ['Kinetis\Mcp\Tests\Fixtures\AccountController::getUserStatus' => $plan]);
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        $result = $dispatcher->callTool($tool, ['userId' => 42]);

        self::assertSame(['userId' => 42, 'status' => 'active'], $result);
    }

    public function test_a_tool_absent_from_the_plan_map_falls_back_to_live_reflection(): void
    {
        $app = new AppScope();
        $app->boot();

        // Binding plans keyed for a completely different tool; this one
        // must still dispatch correctly via live derivePlan().
        $dispatcher = new McpDispatcher($app, ['SomeOther\Class::method' => []]);
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        $result = $dispatcher->callTool($tool, ['userId' => 42]);

        self::assertSame(['userId' => 42, 'status' => 'active'], $result);
    }

    /**
     * The arguments object is closed, exactly as the tool's own
     * inputSchema says: a key naming no parameter is a misspelling or a
     * leftover the tool will never read, so it fails rather than being
     * silently discarded.
     */
    public function test_an_unknown_top_level_argument_is_rejected(): void
    {
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['userId' => 42, 'userID' => 42]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame(['userID'], $e->violations[0]->path);
            self::assertSame('unexpected_field', $e->violations[0]->code);
            self::assertSame('is not expected.', $e->violations[0]->message);
        }
    }

    /**
     * One response tells an agent everything wrong with its call, rather
     * than one mistake per round trip.
     */
    public function test_unknown_arguments_are_combined_with_missing_and_wrong_typed_ones(): void
    {
        $tool = $this->registry()->findTool('get_user_status');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, ['stray' => 1, 'other' => 2]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(
                [['userId'], ['stray'], ['other']],
                array_map(static fn ($violation) => $violation->path, $e->violations),
            );
            self::assertSame(
                ['required', 'unexpected_field', 'unexpected_field'],
                array_map(static fn ($violation) => $violation->code, $e->violations),
            );
        }
    }

    /**
     * A DTO argument's own object is closed by the hydrator, one level
     * in. Its path follows this dispatcher's existing convention for a
     * DTO-typed argument: the DTO's own member name, unprefixed, the
     * same as every other failure inside one (see
     * test_a_defaultless_nullable_nested_field_rejects_omission()).
     */
    public function test_an_unknown_member_of_a_dto_argument_is_rejected(): void
    {
        $tool = $this->registry()->findTool('create_user');
        self::assertNotNull($tool);

        try {
            $this->dispatcher()->callTool($tool, [
                'data' => ['name' => 'Alon', 'email' => 'alon@example.com', 'nmae' => 'typo'],
            ]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(['nmae'], $e->violations[0]->path);
            self::assertSame('unexpected_field', $e->violations[0]->code);
        }
    }

    /**
     * ProgressReporter is injected by the server, so it is not a name a
     * client may send; it is neither required of a call nor accepted
     * from one.
     */
    public function test_the_progress_reporter_is_not_a_client_argument_name(): void
    {
        $registry = new McpRegistry();
        $registry->register(ProgressReportingController::class);
        $tool = $registry->findTool('count_to_three');
        self::assertNotNull($tool);

        self::assertSame(['done' => true], $this->dispatcher()->callTool($tool, []));

        try {
            $this->dispatcher()->callTool($tool, ['progress' => 'mine']);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(['progress'], $e->violations[0]->path);
            self::assertSame('unexpected_field', $e->violations[0]->code);
        }
    }

    /**
     * The inputSchema publishes an #[ObjectMap] argument as an open JSON
     * object, and a real one binds as the plain array the method
     * declares, nested objects included.
     */
    public function test_an_object_map_argument_binds_a_json_object_as_a_plain_array(): void
    {
        $tool = $this->objectMapTool();

        self::assertSame(['type' => 'object', 'additionalProperties' => true], $tool->inputSchema['properties']['meta']);
        self::assertSame(['meta'], $tool->inputSchema['required']);

        $result = $this->dispatcher()->callTool(
            $tool,
            self::jsonArguments('{"meta": {"locale": "en", "prefs": {"theme": "dark"}, "tags": ["a"], "empty": {}}}'),
        );

        self::assertSame(
            ['meta' => ['locale' => 'en', 'prefs' => ['theme' => 'dark'], 'tags' => ['a'], 'empty' => []]],
            $result,
        );
    }

    public function test_a_json_array_for_an_object_map_argument_is_rejected_on_its_path(): void
    {
        try {
            $this->dispatcher()->callTool($this->objectMapTool(), self::jsonArguments('{"meta": ["a", "b"]}'));
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame(['meta'], $e->violations[0]->path);
            self::assertSame('not_a_json_object', $e->violations[0]->code);
        }
    }

    public function test_a_hand_built_object_map_plan_matches_and_binds_like_the_live_one(): void
    {
        $plan = [[
            'name' => 'meta',
            'isProgressReporter' => false,
            'isElicitation' => false,
            'dtoClass' => null,
            'scalarType' => 'array',
            'objectMap' => true,
            'keepObjects' => false,
            'hasDefault' => false,
            'defaultValue' => null,
            'allowsNull' => false,
            'constraints' => [],
        ]];

        self::assertSame($plan, McpDispatcher::derivePlan(new \ReflectionMethod(ObjectMapArgumentToolController::class, 'run')));

        $app = new AppScope();
        $app->boot();
        $compiled = new McpDispatcher($app, [ObjectMapArgumentToolController::class . '::run' => $plan]);
        $tool = $this->objectMapTool();

        self::assertSame(
            ['meta' => ['prefs' => ['theme' => 'dark']]],
            $compiled->callTool($tool, self::jsonArguments('{"meta": {"prefs": {"theme": "dark"}}}')),
        );

        try {
            $compiled->callTool($tool, self::jsonArguments('{"meta": []}'));
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(['meta'], $e->violations[0]->path);
            self::assertSame('not_a_json_object', $e->violations[0]->code);
        }
    }

    public function test_a_keep_objects_plan_records_the_option_and_binds_nested_objects_as_stdclass(): void
    {
        $plan = McpDispatcher::derivePlan(new \ReflectionMethod(KeptObjectMapToolController::class, 'create'));

        self::assertTrue($plan[1]['objectMap']);
        self::assertTrue($plan[1]['keepObjects']);

        $registry = new McpRegistry();
        $registry->register(KeptObjectMapToolController::class);
        $tool = $registry->findTool('kept_object_map');
        self::assertNotNull($tool);

        $app = new AppScope();
        $app->boot();
        $arguments = self::jsonArguments('{"resource": "widgets", "values": {"a": {}, "b": [], "c": {"d": {}}}}');

        foreach ([new McpDispatcher($app), new McpDispatcher($app, [KeptObjectMapToolController::class . '::create' => $plan])] as $dispatcher) {
            $result = $dispatcher->callTool($tool, $arguments);

            self::assertIsArray($result);
            self::assertSame('{"a":{},"b":[],"c":{"d":{}}}', json_encode($result['values'], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param class-string $controller
     */
    #[DataProvider('invalidObjectMapToolProvider')]
    public function test_an_invalid_object_map_declaration_is_refused_at_registration(string $controller, string $message): void
    {
        $this->expectException(UnsupportedDtoDefinitionException::class);
        $this->expectExceptionMessage($message);

        new McpRegistry()->register($controller);
    }

    /**
     * @param class-string $controller
     */
    #[DataProvider('invalidObjectMapToolProvider')]
    public function test_an_invalid_object_map_declaration_is_refused_by_derive_plan(string $controller, string $message): void
    {
        $this->expectException(UnsupportedDtoDefinitionException::class);
        $this->expectExceptionMessage($message);

        McpDispatcher::derivePlan(new \ReflectionMethod($controller, 'run'));
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function invalidObjectMapToolProvider(): array
    {
        return [
            'non-array type' => [ObjectMapOnAStringToolController::class, '#[ObjectMap] only applies to a parameter typed array.'],
            'with #[ListOf]' => [ObjectMapListOfToolController::class, '#[ObjectMap] admits a JSON object and #[ListOf] a JSON array'],
        ];
    }

    private function objectMapTool(): ToolDefinition
    {
        $registry = new McpRegistry();
        $registry->register(ObjectMapArgumentToolController::class);
        $tool = $registry->findTool('object_map_argument');
        self::assertNotNull($tool);

        return $tool;
    }

    /**
     * A tool call's arguments as the MCP application hands them over:
     * the top-level members, with every nested JSON object still marked.
     *
     * @return array<string, mixed>
     */
    private static function jsonArguments(string $json): array
    {
        $converted = JsonTree::convert(json_decode($json, associative: false, flags: JSON_THROW_ON_ERROR));
        self::assertInstanceOf(JsonObject::class, $converted);

        return $converted->toArray();
    }
}
