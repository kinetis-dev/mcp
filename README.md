<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/mcp</strong>
  <br>
  <strong>The native Model Context Protocol server for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/mcp"><img src="https://img.shields.io/packagist/v/kinetis/mcp?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/mcp"><img src="https://img.shields.io/packagist/dt/kinetis/mcp" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/mcp"><img src="https://img.shields.io/packagist/php-v/kinetis/mcp" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/mcp"><img src="https://img.shields.io/packagist/l/kinetis/mcp" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

The [Model Context Protocol](https://modelcontextprotocol.io) server for
[Kinetis](https://github.com/kinetis-dev/kinetis): tools and resources
an AI agent can discover and call, declared with attributes and
validated exactly like HTTP routes.

```php
use Kinetis\Mcp\Attributes\McpTool;

final readonly class AccountController
{
    #[McpTool(name: 'get_user_status', description: 'Retrieve user status by ID')]
    public function getUserStatus(int $userId): array
    {
        return ['userId' => $userId, 'status' => 'active'];
    }
}
```

Two transports: stdio (`kinetis mcp:serve`, how Claude Code, Codex and
most local clients launch a server) and Streamable HTTP (`/mcp`, an
ordinary route), over the JSON-RPC and stdio mechanics in
[`kinetis/mcp-protocol`](https://github.com/kinetis-dev/mcp-protocol).
Both serve MCP `2026-07-28` and `2025-06-18` side by side, chosen per
message: a request declaring its version in `_meta` is answered in the
stateless 2026-07-28 revision, and an `initialize` handshake and
everything after it in 2025-06-18. The server keeps no session state, so
one instance serves a persistent stdio process and a stateless HTTP
route alike. A 2026-07-28 tool call streamed over HTTP is cancelled when
its client closes the stream: `ProgressReporter::isCancelled()` turns
true and the next `report()` throws. A tool can ask the user for an
approval or a value through an injected `Elicitation`: the call returns
the question, the client retries it with the answer, and the tool runs
again from the start, so its action must be idempotent on its arguments.
The answers travel in a `requestState` signed with `MCP_STATE_KEY`.
With [`kinetis/mcp-tasks`](https://github.com/kinetis-dev/mcp-tasks)
installed, a tool declared `#[McpTool(..., task: TaskSupport::Optional)]`
runs as a task of the MCP tasks extension for a client that declares it:
the call answers a task handle and a queue worker runs the tool.
`TaskSupport::Required` runs it only as a task. Every message is its own
unit of work: a fresh request scope,
transaction rollback for anything a tool leaves open, disposal once the
response is written. The `mcp` middleware group authenticates the HTTP
endpoint with the same middleware the auth packages ship for routes, and
the identity they resolve reaches the tool; without one, `/mcp` answers
`401` and dispatches nothing, unless `MCP_HTTP_PUBLIC=true` opens it. A
deployment that pre-warms `.kinetis-cache/` runs `bin/kinetis build` in
the deploy that upgrades this package, so its compiled `mcp` group
carries the guard. An unexpected exception (a tool, a resource, or the
logger reporting either one) never crashes the server or reaches the
client as anything more than a fixed, generic message; see the "Error
handling" section at
[kinetis.dev/docs/mcp.html](https://kinetis.dev/docs/mcp.html).

## Provides

Installing this package is what opts it in: it registers the following
automatically, through the `extra.kinetis` declaration in its
`composer.json` (see
[kinetis.dev/docs/cli.html](https://kinetis.dev/docs/cli.html)):

- **A command** on `vendor/bin/kinetis`: `mcp:serve`, the stdio
  transport.
- **A route**: `POST /mcp`, the Streamable HTTP transport, wrapped by
  two permanent members of the `mcp` middleware group: the spec-required
  `Origin` validation, and the identity guard that keeps the endpoint
  closed to unauthenticated callers.
- **A service binding**: `McpServer`, built lazily on first use from
  your application's own discovered tools and resources.

Nothing else: no global middleware, event listeners, or other routes.

## Configuration

Read from the environment (or `.env`) via `Kinetis\Config`:

| Key | Default | Purpose |
| --- | --- | --- |
| `MCP_ALLOWED_ORIGINS` | *(empty)* | Comma-separated exact `Origin` values allowed on `/mcp`. Empty rejects any request that sends an `Origin` header at all; requests without one (CLI clients, server-to-server) always pass. |
| `MCP_HTTP_PUBLIC` | `false` | Serves `/mcp` to unauthenticated callers. Left at `false`, a request no `mcp`-group middleware registered a `CurrentUserInterface` for is answered `401` before anything is dispatched; see the "Securing the HTTP transport" section at [kinetis.dev/docs/mcp.html](https://kinetis.dev/docs/mcp.html). |
| `MCP_STATE_KEY` | *(unset)* | The key, at least 32 bytes, that signs the state of a tool asking the user for input; generate one with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Unset, such a call fails with an internal error and nothing is issued or accepted. Needed only by tools that call `Elicitation::elicit()`. |
| `MCP_DISCOVERY_PATHS` | *(unset)* | Comma-separated sub-paths (relative to each PSR-4 base directory) restricting tool/resource discovery, for a large application that wants a bounded scan. |

## Installation

```sh
composer require kinetis/mcp
```

Requires PHP 8.5 or 8.6 and [`kinetis/framework`](https://github.com/kinetis-dev/framework).
Full documentation:
[kinetis.dev/docs/mcp.html](https://kinetis.dev/docs/mcp.html).

## License

MIT. See [LICENSE](LICENSE).
