<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;
use Assistant\Exception\AuthorizationException;

/**
 * Combines token scopes with server-wide permission switches.
 *
 * Filesystem capabilities (read/write/delete/archive) are gated by the top-level
 * permissions. Module capabilities are gated by a nested permissions object and the
 * module register switch, so the database and diagnostics modules can be enabled or
 * disabled independently of the filesystem module.
 */
final class Authorization
{
    /** @return list<string> */
    public const FILESYSTEM_SCOPES = ['read', 'write', 'delete', 'archive'];

    /** Capability -> permissions.database.* key. @return list<string> */
    public const DB_CAPABILITIES = ['db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop'];

    public function __construct(private readonly Config $config)
    {
    }

    public function scopeEnabled(string $scope): bool
    {
        if ($scope === 'read') {
            return true;
        }
        if (in_array($scope, self::FILESYSTEM_SCOPES, true)) {
            return $this->config->get('permissions.' . $scope, true) === true;
        }

        // Database capability tokens (db_read, db_write, ...).
        if (in_array($scope, self::DB_CAPABILITIES, true)) {
            return $this->databaseCapabilityEnabled($scope);
        }

        if ($scope === 'server_info') {
            return $this->moduleEnabled('server_info') && $this->config->get('permissions.server_info.enabled', false) === true;
        }

        return false;
    }

    /**
     * Effective scopes: every capability the token holds AND the server has enabled.
     *
     * @param list<string> $tokenScopes
     * @return list<string>
     */
    public function effectiveScopes(array $tokenScopes): array
    {
        $out = [];
        foreach (self::FILESYSTEM_SCOPES as $scope) {
            if (in_array($scope, $tokenScopes, true) && $this->scopeEnabled($scope)) {
                $out[] = $scope;
            }
        }
        if ($this->moduleEnabled('database')) {
            foreach (self::DB_CAPABILITIES as $cap) {
                if (in_array($cap, $tokenScopes, true) && $this->scopeEnabled($cap)) {
                    $out[] = $cap;
                }
            }
        }
        if (in_array('server_info', $tokenScopes, true) && $this->scopeEnabled('server_info')) {
            $out[] = 'server_info';
        }

        return $out;
    }

    /**
     * Assert that all required scopes are effective; throw a descriptive error otherwise.
     *
     * @param list<string> $tokenScopes
     * @param list<string> $requiredScopes
     */
    public function assertAllowed(array $tokenScopes, array $requiredScopes, string $action): void
    {
        $effective = $this->effectiveScopes($tokenScopes);
        $missing = array_diff($requiredScopes, $effective);
        foreach ($missing as $scope) {
            if ($this->moduleForScope((string) $scope) === 'database' && !$this->moduleEnabled('database')) {
                throw new AuthorizationException('The database module is disabled on this server.');
            }
            if ($this->moduleForScope((string) $scope) === 'server_info' && !$this->moduleEnabled('server_info')) {
                throw new AuthorizationException('The server diagnostics module is disabled on this server.');
            }
            throw new AuthorizationException(sprintf(
                'This token is not authorized for "%s" (requires capability: %s).',
                $action,
                (string) $scope,
            ));
        }
    }

    public function moduleEnabled(string $module): bool
    {
        if ($module === 'database') {
            return $this->config->get('modules.database', false) === true
                && $this->config->get('database.enabled', false) === true
                && $this->config->get('permissions.database.enabled', true) === true;
        }
        if ($module === 'server_info') {
            return $this->config->get('modules.server_info', true) === true;
        }
        return true;
    }

    /**
     * Confirm a single capability is currently effective (used at execution time to
     * re-verify before a destructive operation).
     *
     * @param list<string> $tokenScopes
     */
    public function capabilityEffective(array $tokenScopes, string $capability): bool
    {
        return in_array($capability, $this->effectiveScopes($tokenScopes), true);
    }

    /**
     * Global read-only override for the database module.
     */
    public function databaseReadonly(): bool
    {
        return $this->config->get('permissions.database.readonly', false) === true;
    }

    /**
     * Whether destructive database operations require the two-phase confirmation workflow.
     */
    public function databaseRequiresConfirmation(): bool
    {
        // Confirmation for deletions/irreversible ops is always on (a security floor),
        // but can be turned off only for "destructive_sql" via the database config.
        return $this->config->get('database.require_confirmation_for_destructive', true) === true;
    }

    private function databaseCapabilityEnabled(string $capability): bool
    {
        if (!$this->moduleEnabled('database')) {
            return false;
        }
        $permKey = str_replace('db_', '', $capability);
        if ($this->config->get('permissions.database.' . $permKey, false) !== true) {
            return false;
        }
        // Read capability is never blocked by the readonly override.
        if ($this->databaseReadonly() && $capability !== 'db_read') {
            return false;
        }
        return true;
    }

    private function moduleForScope(string $scope): ?string
    {
        if (in_array($scope, self::DB_CAPABILITIES, true)) {
            return 'database';
        }
        if ($scope === 'server_info') {
            return 'server_info';
        }
        return null;
    }
}
