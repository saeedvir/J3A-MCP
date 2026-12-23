<?php

declare(strict_types=1);

namespace Assistant;

use Assistant\App\Application;
use Assistant\Archive\ZipManager;
use Assistant\ConfigUi\ConfigUiController;
use Assistant\Core\Config;
use Assistant\Core\Container;
use Assistant\Database\Confirmation\ConfirmationManager;
use Assistant\Database\ConnectionFactory;
use Assistant\Database\DatabaseManager;
use Assistant\Database\Export\DatabaseExporter;
use Assistant\Database\Query\QueryExecutor;
use Assistant\Database\Schema\SchemaInspector;
use Assistant\Filesystem\DirectoryManager;
use Assistant\Filesystem\FileManager;
use Assistant\Filesystem\FileReader;
use Assistant\Filesystem\FileSearcher;
use Assistant\Filesystem\FileWriter;
use Assistant\Logging\AuditLogger;
use Assistant\Logging\Logger;
use Assistant\Mcp\McpServer;
use Assistant\Mcp\StreamableHttpTransport;
use Assistant\Mcp\Tool\ArchiveTools;
use Assistant\Mcp\Tool\DatabaseTools;
use Assistant\Mcp\Tool\EditTools;
use Assistant\Mcp\Tool\FilesystemTools;
use Assistant\Mcp\Tool\SearchTools;
use Assistant\Mcp\Tool\ServerInfoTools;
use Assistant\Mcp\Tool\ToolDispatcher;
use Assistant\Mcp\Tool\ToolRegistry;
use Assistant\Security\Authentication;
use Assistant\Security\Authorization;
use Assistant\Security\PathGuard;
use Assistant\Security\RateLimiter;
use Assistant\Security\SecurityValidator;
use Assistant\Security\SessionStore;
use Assistant\Server\CapabilityDetector;
use Assistant\Server\OperatingSystemDetector;
use Assistant\Server\PhpConfigInspector;
use Assistant\Server\ServerInfoProvider;
use Assistant\Server\WebServerDetector;

/**
 * Wires the dependency graph without any framework. Every service is created lazily.
 */
final class Bootstrap
{
    public static function create(?string $configPath = null): Container
    {
        $projectRoot = dirname(__DIR__);
        $container = new Container();

        $container->factory('config', static function () use ($configPath, $projectRoot): Config {
            $config = Config::load($configPath, $projectRoot);
            date_default_timezone_set((string) $config->get('app.timezone'));
            return $config;
        });

        $container->factory('logger', static function (Container $c): Logger {
            $config = $c->get('config');
            return new Logger(
                (bool) $config->get('logging.enabled'),
                (string) $config->get('logging.directory'),
                (string) $config->get('logging.level'),
                (int) $config->get('logging.max_file_bytes'),
                (int) $config->get('logging.max_files'),
                (int) $config->get('logging.retention_days'),
                (string) $config->get('app.timezone'),
            );
        });

        $container->factory('audit', static fn (Container $c): AuditLogger => new AuditLogger($c->get('logger')));

        $container->factory('security.validator', static fn (Container $c): SecurityValidator => new SecurityValidator(
            $c->get('config'),
            $c->get('audit'),
            $c->get('logger'),
        ));

        $container->factory('security.authentication', static fn (Container $c): Authentication => new Authentication(
            $c->get('config'),
            $c->get('audit'),
        ));

        $container->factory('security.authorization', static fn (Container $c): Authorization => new Authorization($c->get('config')));

        $container->factory('rate_limiter', static fn (Container $c): RateLimiter => new RateLimiter(
            $c->get('config'),
            (string) $c->get('config')->get('storage.cache_directory'),
        ));

        $container->factory('sessions', static fn (Container $c): SessionStore => new SessionStore(
            $c->get('config'),
            (string) $c->get('config')->get('storage.cache_directory'),
        ));

        $container->factory('path_guard', static fn (Container $c): PathGuard => new PathGuard(
            $c->get('config'),
            $c->get('audit'),
        ));

        $container->factory('file_reader', static fn (Container $c): FileReader => new FileReader($c->get('path_guard'), $c->get('config')));
        $container->factory('file_writer', static fn (Container $c): FileWriter => new FileWriter($c->get('path_guard'), $c->get('config')));
        $container->factory('file_manager', static fn (Container $c): FileManager => new FileManager($c->get('path_guard'), $c->get('config')));
        $container->factory('directory_manager', static fn (Container $c): DirectoryManager => new DirectoryManager($c->get('path_guard'), $c->get('config')));
        $container->factory('file_searcher', static fn (Container $c): FileSearcher => new FileSearcher($c->get('path_guard'), $c->get('config')));
        $container->factory('zip_manager', static fn (Container $c): ZipManager => new ZipManager($c->get('path_guard'), $c->get('config'), $c->get('audit')));

        $container->factory('tool_registry', static function (Container $c): ToolRegistry {
            $registry = new ToolRegistry();
            (new FilesystemTools($c->get('directory_manager'), $c->get('file_manager'), $c->get('file_reader'), $c->get('config')))->register($registry);
            (new EditTools($c->get('file_writer'), $c->get('file_manager'), $c->get('directory_manager'), $c->get('config')))->register($registry);
            (new SearchTools($c->get('file_searcher')))->register($registry);
            (new ArchiveTools($c->get('zip_manager')))->register($registry);

            $config = $c->get('config');

            // Database module: register its tools only when the module switch and
            // the database.enabled gate are both on, so a disabled module exposes
            // no tools and cannot be reached through any alternative endpoint.
            if ($config->get('modules.database', false) === true && $config->get('database.enabled', false) === true) {
                (new DatabaseTools(
                    $c->get('db.manager'),
                    $c->get('db.inspector'),
                    $c->get('db.exporter'),
                    $config,
                    $c->get('audit'),
                ))->register($registry);
            }

            // Server diagnostics module.
            if ($config->get('modules.server_info', true) === true) {
                (new ServerInfoTools(
                    $c->get('server.providers'),
                    $c->get('server.php_config'),
                    $config,
                ))->register($registry);
            }

            return $registry;
        });

        // --- Database module services (lazy; only touched when the module is on) ---
        $container->factory('db.factory', static fn (Container $c): ConnectionFactory => new ConnectionFactory($c->get('config')));
        $container->factory('db.confirmations', static fn (Container $c): ConfirmationManager => new ConfirmationManager(
            $c->get('config'),
            $c->get('audit'),
            (string) $c->get('config')->get('storage.cache_directory'),
        ));
        $container->factory('db.executor', static fn (Container $c): QueryExecutor => new QueryExecutor($c->get('config')));
        $container->factory('db.manager', static fn (Container $c): DatabaseManager => new DatabaseManager(
            $c->get('config'),
            $c->get('db.factory'),
            $c->get('db.executor'),
            $c->get('db.confirmations'),
            $c->get('security.authorization'),
            $c->get('audit'),
        ));
        $container->factory('db.inspector', static fn (Container $c): SchemaInspector => new SchemaInspector($c->get('db.manager')));
        $container->factory('db.exporter', static fn (Container $c): DatabaseExporter => new DatabaseExporter(
            $c->get('config'),
            $c->get('db.manager'),
            $c->get('audit'),
        ));

        // --- Server diagnostics services ---
        $container->factory('server.php_config', static fn (Container $c): PhpConfigInspector => new PhpConfigInspector($c->get('config')));
        $container->factory('server.providers', static function (Container $c): ServerInfoProvider {
            $config = $c->get('config');
            return new ServerInfoProvider(
                $config,
                new OperatingSystemDetector(),
                new WebServerDetector(),
                new CapabilityDetector(),
                $c->get('server.php_config'),
                $c->get('db.manager'),
            );
        });

        $container->factory('tool_dispatcher', static fn (Container $c): ToolDispatcher => new ToolDispatcher(
            $c->get('tool_registry'),
            $c->get('security.authorization'),
            $c->get('audit'),
            $c->get('logger'),
        ));

        $container->factory('mcp_server', static fn (Container $c): McpServer => new McpServer(
            $c->get('config'),
            $c->get('tool_dispatcher'),
            $c->get('sessions'),
        ));

        $container->factory('mcp_transport', static fn (Container $c): StreamableHttpTransport => new StreamableHttpTransport(
            $c->get('config'),
            $c->get('security.validator'),
            $c->get('security.authentication'),
            $c->get('rate_limiter'),
            $c->get('mcp_server'),
            $c->get('sessions'),
            $c->get('audit'),
            $c->get('logger'),
        ));

        $container->factory('config_ui', static fn (Container $c): ConfigUiController => new ConfigUiController(
            $c->get('config'),
            $c->get('security.validator'),
            $c->get('rate_limiter'),
            $c->get('audit'),
            $c->get('logger'),
        ));

        $container->factory('app', static fn (Container $c): Application => new Application(
            $c->get('config'),
            $c->get('mcp_transport'),
            $c->get('security.validator'),
            $c->get('security.authentication'),
            $c->get('logger'),
            $c->get('config_ui'),
        ));

        return $container;
    }
}
