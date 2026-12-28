<?php

declare(strict_types=1);

namespace Kinetis\McpConformance;

use Kinetis\Mcp\Attributes\McpResource;

/**
 * The reference text resource the MCP conformance suite reads by URI. The
 * binary and templated ones need blob and URI-template support, which this
 * server does not have.
 */
final readonly class ConformanceResources
{
    #[McpResource(uri: 'test://static-text', name: 'static-text', description: 'A fixed text resource')]
    public function staticText(): string
    {
        return 'This is the content of the static text resource.';
    }
}
