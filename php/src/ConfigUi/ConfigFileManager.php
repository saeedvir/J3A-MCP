<?php

declare(strict_types=1);

namespace Assistant\ConfigUi;

use Assistant\Core\Config;
use Assistant\Exception\ConfigException;

/**
 * Safe reader/writer for the configured .assistant-config file used by the
 * /config-mcp administration UI. Every candidate write is validated by
 * Config::load() on a temporary copy in the same directory before the real
 * file is replaced, and raw JSON (including ${ENV:...} placeholders) is
 * preserved except for the explicit password-hash update.
 */
final class ConfigFileManager
{
    public const DEFAULT_USERNAME = 'admin';
    public const DEFAULT_PASSWORD = 'admin';
    public const MAX_CONFIG_BYTES = 4_194_304;

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Reload and validate the current on-disk configuration (fresh password hash).
     */
    public function freshConfig(): Config
    {
        return Config::load($this->config->configPath(), $this->config->projectRoot());
    }

    public function raw(): string
    {
        $path = $this->config->configPath();
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            throw new ConfigException('Configuration file is empty or unreadable.');
        }
        return $raw;
    }

    public static function isDefaultPassword(string $hash): bool
    {
        return $hash === '' || password_verify(self::DEFAULT_PASSWORD, $hash);
    }

    public function verifyCredentials(string $username, string $password, string $hash): bool
    {
        if (!hash_equals(self::DEFAULT_USERNAME, $username)) {
            return false;
        }
        if (strlen($password) > 500 || str_contains($password, "\0")) {
            return false;
        }
        if ($hash === '') {
            return hash_equals(self::DEFAULT_PASSWORD, $password);
        }
        return password_verify($password, $hash);
    }

    public function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function validateNewPassword(string $password): void
    {
        if (str_contains($password, "\0")) {
            throw new ConfigException('New password contains invalid characters.');
        }
        $length = strlen($password);
        if ($length < 8 || $length > 72) {
            throw new ConfigException('New password must be between 8 and 72 bytes long.');
        }
        if ($password === self::DEFAULT_PASSWORD) {
            throw new ConfigException('New password must not be the default password.');
        }
    }

    public function saveRaw(string $json): void
    {
        $this->validateAndReplace($json);
    }

    /**
     * Rewrite only admin.password_hash in the raw configuration file. Other
     * sections, including secrets and ${ENV:...} placeholders, are kept as-is.
     */
    public function updatePasswordHash(string $hash): void
    {
        $raw = $this->raw();
        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ConfigException('Configuration file is not valid JSON.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new ConfigException('Configuration root must be a JSON object.');
        }
        if (!isset($data['admin']) || !is_array($data['admin']) || array_is_list($data['admin'])) {
            $data['admin'] = [];
        }
        $data['admin']['password_hash'] = $hash;
        try {
            $encoded = json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            throw new ConfigException('Unable to encode configuration.');
        }
        $this->validateAndReplace($encoded . "\n");
    }

    private function validateAndReplace(string $json): void
    {
        if (trim($json) === '') {
            throw new ConfigException('Configuration content must not be empty.');
        }
        if (strlen($json) > self::MAX_CONFIG_BYTES) {
            throw new ConfigException(sprintf('Configuration content exceeds the %d byte limit.', self::MAX_CONFIG_BYTES));
        }

        $path = $this->config->configPath();
        $dir = dirname($path);
        if (!is_writable($path) || !is_writable($dir)) {
            throw new ConfigException('The configuration file or its directory is not writable.');
        }

        $tmp = @tempnam($dir, 'assistant-config-');
        if (!is_string($tmp) || $tmp === '') {
            throw new ConfigException('Unable to create a temporary configuration file.');
        }
        $moved = false;
        try {
            if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
                throw new ConfigException('Unable to write the temporary configuration file.');
            }
            @chmod($tmp, 0600);

            // Full validation (JSON structure, required sections, ranges, paths, env
            // interpolation) happens on the temporary copy before touching the real file.
            try {
                Config::load($tmp, $this->config->projectRoot());
            } catch (ConfigException $e) {
                throw new ConfigException($e->getMessage(), 0, $e);
            }

            $perms = @fileperms($path);
            if (is_int($perms)) {
                @chmod($tmp, $perms & 0777);
            }
            if (@rename($tmp, $path)) {
                $moved = true;
                return;
            }
            // Some Windows PHP builds refuse rename() over an existing file. Fall
            // back to a locked in-place write there only; Unix should stay atomic.
            if (DIRECTORY_SEPARATOR === '\\' && @file_put_contents($path, $json, LOCK_EX) !== false) {
                return;
            }
            throw new ConfigException('Unable to replace the configuration file. Check file permissions.');
        } finally {
            if (!$moved && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
