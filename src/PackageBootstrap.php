<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Composer\InstalledVersions;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ServerInfo;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Declared via `extra.kinetis`: binds the shared {@see McpServer} around
 * this package's own {@see KinetisMcpApplication}, so the /mcp route
 * ({@see Http\McpController}, discovered from this package's own scan
 * root) and `kinetis mcp:serve` resolve one shared server with nothing to
 * register. Installing the package is the whole setup.
 *
 * {@see McpRegistry} is not discovered here at all; it is declared as
 * this package's own `extra.kinetis` `discovery` class instead, so the
 * framework compiles, caches and binds it before this method ever runs
 * (see `Kinetis\Cache\PluginDiscovery`). This factory assembles the
 * runtime server around whatever is already bound, resolved on first use:
 * a `/mcp` request or an `mcp:serve` boot that never happens never pays
 * for it. `MCP_STATE_KEY` is read then too, so an application that never
 * elicits needs no key.
 */
final readonly class PackageBootstrap implements PackageBootstrapInterface
{
    private const string PACKAGE = 'kinetis/mcp';

    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $app->bind(McpServer::class, static function (ContainerInterface $container): McpServer {
            /** @var McpRegistry $registry */
            $registry = $container->get(McpRegistry::class);
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);
            /** @var Config $config */
            $config = $container->get(Config::class);
            // Bound by kinetis/mcp-tasks; without it every tool runs inline.
            $tasks = $container->has(McpTaskRunner::class) ? $container->get(McpTaskRunner::class) : null;
            \assert($tasks === null || $tasks instanceof McpTaskRunner);

            return new McpServer(
                new ServerInfo('Kinetis', self::version()),
                new KinetisMcpApplication(
                    $registry,
                    new McpDispatcher($container),
                    $logger,
                    new RequestStateSigner($config->get('MCP_STATE_KEY')),
                    $tasks,
                ),
            );
        });
    }

    /**
     * The version Composer records for the installed kinetis/mcp package,
     * which `initialize`, `server/discover` and every modern result report
     * as the server's version.
     *
     * @throws RuntimeException when Composer records no version for this
     *         package, so the server cannot state its own version.
     */
    private static function version(): string
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getPrettyVersion(self::PACKAGE) : null;

        return $version ?? throw new RuntimeException('No installed ' . self::PACKAGE . ' package was found, so the server cannot state its own version.');
    }
}
