<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\Elicitation;
use Kinetis\McpProtocol\ElicitationRequest;

/**
 * Tools that ask the user before they act: one approval with an optional
 * reason, two questions in a row, two questions at once, and one whose
 * schema an elicitation cannot carry. Each run is counted, so a test can see a tool re-run from
 * the start on every retry.
 */
final class ApprovalToolController
{
    public static int $runs = 0;

    #[McpTool(name: 'delete_order', description: 'Deletes an order once the user approves')]
    public function delete(int $orderId, Elicitation $elicitation): array
    {
        self::$runs++;
        $answer = $elicitation->elicit('confirm', "Delete order {$orderId}?", [
            'type' => 'object',
            'properties' => ['reason' => ['type' => 'string', 'maxLength' => 40]],
        ]);

        return $answer->accepted()
            ? ['deleted' => $orderId, 'reason' => $answer->content['reason'] ?? null]
            : ['deleted' => null, 'action' => $answer->action->value];
    }

    #[McpTool(name: 'export_report', description: 'Asks for a format, then for a confirmation')]
    public function export(Elicitation $elicitation): array
    {
        self::$runs++;
        $format = $elicitation->elicit('format', 'Which format?', [
            'type' => 'object',
            'properties' => ['format' => ['type' => 'string', 'enum' => ['csv', 'json']], 'note' => ['type' => 'string']],
            'required' => ['format'],
        ]);
        $confirm = $elicitation->elicit('confirm', 'Send the report?', ['type' => 'object', 'properties' => []]);

        return ['format' => $format->content['format'] ?? null, 'sent' => $confirm->accepted()];
    }

    #[McpTool(name: 'book_trip', description: 'Asks for the dates and a seat at once')]
    public function book(Elicitation $elicitation): array
    {
        self::$runs++;
        $answers = $elicitation->elicitAll([
            'dates' => new ElicitationRequest('Which dates?', ['type' => 'object', 'properties' => ['dates' => ['type' => 'string']], 'required' => ['dates']]),
            'seat' => new ElicitationRequest('Which seat?', ['type' => 'object', 'properties' => ['seat' => ['type' => 'string', 'enum' => ['aisle', 'window']]], 'required' => ['seat']]),
        ]);

        return ['dates' => $answers['dates']->content['dates'] ?? null, 'seat' => $answers['seat']->content['seat'] ?? null];
    }

    #[McpTool(name: 'nested_question', description: 'Asks with a schema an elicitation cannot carry')]
    public function nested(Elicitation $elicitation): array
    {
        $elicitation->elicit('address', 'Where?', [
            'type' => 'object',
            'properties' => ['address' => ['type' => 'object', 'properties' => []]],
        ]);

        return [];
    }
}
