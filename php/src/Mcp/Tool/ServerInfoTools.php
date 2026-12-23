<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Core\Config;
use Assistant\Exception\ToolException;
use Assistant\Server\PhpConfigInspector;
use Assistant\Server\ServerInfoProvider;

/**
 * Server information & diagnostics tools (6). Read-only, native PHP only (no shell,
 * no phpinfo()), every tool is gated by the server_info scope plus a fine-grained
 * permissions.server_info.* switch enforced at execution time.
 */
final class ServerInfoTools
{
    public function __construct(
        private readonly ServerInfoProvider $provider,
        private readonly PhpConfigInspector $phpConfig,
        private readonly Config $config,
    ) {
    }

    /** @return array<string, bool> */
    private static function readOnly(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    public function register(ToolRegistry $registry): void
    {
        $registry->register(new ClosureTool(
            'server_get_info',
            'Get server info',
            'Report operating system, PHP runtime, web server identification, timezone and current time. Values PHP cannot observe are reported null, never guessed. Client-supplied headers are not trusted for web-server identification.',
            Schema::object([], []),
            ['server_info'],
            function (): array {
                $this->assertEnabled('general');
                return $this->provider->generalInfo();
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'server_get_web_server_info',
            'Get web server info',
            'Detect the web server (Apache/Nginx/LiteSpeed/IIS/unknown) and the PHP execution mode (FPM/CGI/CLI/mod_php) from server variables only. Unidentifiable setups are reported as unknown with a note, never guessed.',
            Schema::object([], []),
            ['server_info'],
            function (): array {
                $this->assertEnabled('web_server_info');
                return $this->provider->webServerInfo();
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'server_get_php_info',
            'Get PHP runtime info',
            'Report PHP version, SAPI, integer size, loaded extensions, available PDO drivers, execution limits and capability detection. Uses native PHP functions only (no phpinfo(), no shell).',
            Schema::object([], []),
            ['server_info'],
            function (): array {
                $this->assertEnabled('php_info');
                return $this->provider->phpInfo();
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'server_get_php_config',
            'Inspect PHP configuration',
            'Inspect effective PHP ini directives and the loaded php.ini location. The raw ini file is only returned when the include_ini_file argument AND permissions.server_info.php_ini_file_read are both enabled; sensitive lines are redacted either way.',
            Schema::object([
                'directives' => Schema::stringList('Specific directive names to include (omit for the recommended set).', 100),
                'include_ini_file' => Schema::boolean('Also return the (redacted) contents of the loaded php.ini file. Requires permissions.server_info.php_ini_file_read.', false),
            ], []),
            ['server_info'],
            function (array $a): array {
                Input::assertKnown($a, ['directives', 'include_ini_file']);
                $this->assertEnabled('php_config');
                $directives = $this->phpConfig->config(Input::optionalStringList($a, 'directives', [], 100));
                $out = ['php_config' => $directives];
                if (Input::optionalBool($a, 'include_ini_file', false)) {
                    $out['ini_file'] = $this->phpConfig->iniFileContents();
                }
                return $out;
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'server_check_capabilities',
            'Check server capabilities',
            'Structured capability report: PHP version, OS family, web server identification, extension availability (required vs optional), shell/process function availability and derived limitations. Detection is reflection-only, never command execution.',
            Schema::object([], []),
            ['server_info'],
            function (): array {
                $this->assertEnabled('general');
                return $this->provider->capabilities();
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'server_get_database_info',
            'Get database server info',
            'For each enabled, configured database connection: driver, engine, server version, active database, charset, collation and connection status. Credentials and connection secrets are never returned; failures are sanitized.',
            Schema::object([], []),
            ['server_info'],
            function (): array {
                $this->assertEnabled('database_info');
                return $this->provider->databaseInfo();
            },
            self::readOnly()
        ));
    }

    private function assertEnabled(string $switch): void
    {
        if ($this->config->get('permissions.server_info.enabled', true) !== true) {
            throw new ToolException('The server diagnostics module is disabled by permissions.server_info.enabled.');
        }
        $key = 'permissions.server_info.' . $switch;
        if ($this->config->get($key, true) !== true) {
            throw new ToolException(sprintf('This diagnostics capability is disabled by %s.', $key));
        }
    }
}
