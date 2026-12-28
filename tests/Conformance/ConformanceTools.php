<?php

declare(strict_types=1);

namespace Kinetis\McpConformance;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\McpProtocol\ToolResult;

/**
 * The reference tools the MCP conformance suite calls by name. Only the
 * ones this server can express are here: it returns text results, asks the
 * user through elicitation, and has no sampling, roots, prompts,
 * completion or logging.
 */
final readonly class ConformanceTools
{
    #[McpTool(name: 'test_simple_text', description: 'Returns a fixed text result')]
    public function simpleText(): ToolResult
    {
        return ToolResult::text('This is a simple text response for testing.');
    }

    #[McpTool(name: 'test_error_handling', description: 'Always returns an error result')]
    public function errorHandling(): ToolResult
    {
        return ToolResult::error('This tool intentionally returns an error for testing');
    }

    #[McpTool(name: 'test_tool_with_progress', description: 'Reports progress three times')]
    public function withProgress(ProgressReporter $progress): ToolResult
    {
        foreach ([0, 50, 100] as $step) {
            $progress->report($step, 100);
        }

        return ToolResult::text('Progress reported.');
    }

    #[McpTool(name: 'test_input_required_result_elicitation', description: 'Asks for a name')]
    public function elicitation(Elicitation $elicitation): ToolResult
    {
        $answer = $elicitation->elicit('user_name', 'What is your name?', self::schema('name', 'string'));

        return ToolResult::text('Hello, ' . self::text($answer->content['name'] ?? null) . '!');
    }

    #[McpTool(name: 'test_input_required_result_request_state', description: 'Asks for a confirmation')]
    public function requestState(Elicitation $elicitation): ToolResult
    {
        $elicitation->elicit('confirm', 'Please confirm', self::schema('ok', 'boolean'));

        return ToolResult::text('state-ok');
    }

    #[McpTool(name: 'test_input_required_result_tampered_state', description: 'Asks for a confirmation')]
    public function tamperedState(Elicitation $elicitation): ToolResult
    {
        $elicitation->elicit('confirm', 'Please confirm', self::schema('ok', 'boolean'));

        return ToolResult::text('state-ok');
    }

    #[McpTool(name: 'test_input_required_result_multi_round', description: 'Asks for a name, then a colour')]
    public function multiRound(Elicitation $elicitation): ToolResult
    {
        $name = $elicitation->elicit('step1', 'Step 1: What is your name?', self::schema('name', 'string'));
        $color = $elicitation->elicit('step2', 'Step 2: What is your favorite color?', self::schema('color', 'string'));

        return ToolResult::text(
            self::text($name->content['name'] ?? null) . ' likes ' . self::text($color->content['color'] ?? null) . '.',
        );
    }

    /** @return array<string, mixed> */
    public static function schema(string $property, string $type): array
    {
        return [
            'type' => 'object',
            'properties' => [$property => ['type' => $type]],
            'required' => [$property],
        ];
    }

    public static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
