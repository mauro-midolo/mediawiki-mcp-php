<?php

declare(strict_types=1);

namespace MediaWikiMcp\Config;

/**
 * Loads config.php (or environment variables) into a Config object.
 *
 * Search order for the PHP file:
 *   1. the path in the MEDIAWIKI_MCP_CONFIG environment variable;
 *   2. ../config/config.php relative to src/ (recommended, can live outside the web root);
 *   3. config.php next to index.php (1.0.0 layout).
 *
 * Environment variables with the MEDIAWIKI_MCP_ prefix override file values.
 */
final class ConfigLoader
{
    /** Environment variable => config key and type. */
    private const ENV = [
        'ENABLED' => ['enabled', 'bool'],
        'API' => ['api', 'string'],
        'ENDPOINT' => ['endpoint', 'string'],
        'BOT_USER' => ['bot_user', 'string'],
        'BOT_PASSWORD' => ['bot_password', 'string'],
        'WIKI_OAUTH_TOKEN' => ['wiki_oauth_token', 'string'],
        'MODE' => ['mode', 'string'],
        'TOKEN_SHA256' => ['token_sha256', 'string'],
        'SECRET_KEY' => ['secret_key', 'string'],
        'STORAGE_PATH' => ['storage_path', 'string'],
        'ALLOW_WRITE' => ['allow_write', 'bool'],
        'ALLOW_UPLOAD' => ['allow_upload', 'bool'],
        'ALLOW_RESTORE' => ['allow_restore', 'bool'],
        'ALLOW_DELETE' => ['allow_delete', 'bool'],
        'CACHE_ENABLED' => ['cache.enabled', 'bool'],
        'CACHE_TTL' => ['cache.ttl', 'int'],
        'AUDIT_ENABLED' => ['audit.enabled', 'bool'],
        'AUDIT_PATH' => ['audit.path', 'string'],
        'RATE_LIMIT_ENABLED' => ['rate_limit.enabled', 'bool'],
        'HTTP_VERSION' => ['http.http_version', 'string'],
        'CA_FILE' => ['http.ca_file', 'string'],
        'DIAGNOSTICS_ENABLED' => ['diagnostics.enabled', 'bool'],
        'DIAGNOSTICS_TOKEN_SHA256' => ['diagnostics.token_sha256', 'string'],
    ];

    /**
     * @param array<string, string>|null $env Environment override for tests.
     * @throws ConfigException When no configuration source exists.
     */
    public static function load(?array $env = null): Config
    {
        $env ??= self::environment();
        $file = self::locate($env);
        $raw = [];
        $dir = dirname(__DIR__, 2) . '/config';
        if ($file !== null) {
            $loaded = (static fn (string $f): mixed => require $f)($file);
            if (!is_array($loaded)) {
                throw new ConfigException('The configuration file must return an array.');
            }
            $raw = $loaded;
            $dir = dirname($file);
        } elseif (!isset($env['MEDIAWIKI_MCP_API'])) {
            throw new ConfigException('Missing configuration');
        }
        return new Config(self::applyEnv($raw, $env), $dir);
    }

    /** @param array<string, string> $env */
    public static function locate(array $env): ?string
    {
        $candidates = [];
        if (($env['MEDIAWIKI_MCP_CONFIG'] ?? '') !== '') {
            $candidates[] = $env['MEDIAWIKI_MCP_CONFIG'];
        }
        $candidates[] = dirname(__DIR__, 2) . '/config/config.php';
        $candidates[] = dirname(__DIR__) . '/config.php';
        foreach ($candidates as $c) {
            if (is_file($c) && is_readable($c)) {
                return $c;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    public static function applyEnv(array $raw, array $env): array
    {
        foreach (self::ENV as $name => [$key, $type]) {
            $value = $env['MEDIAWIKI_MCP_' . $name] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $typed = match ($type) {
                'bool' => in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true),
                'int' => ctype_digit(trim($value)) ? (int)trim($value) : null,
                default => $value,
            };
            if ($typed === null) {
                continue;
            }
            $ref = &$raw;
            $parts = explode('.', $key);
            foreach ($parts as $i => $part) {
                if ($i === count($parts) - 1) {
                    $ref[$part] = $typed;
                } else {
                    if (!isset($ref[$part]) || !is_array($ref[$part])) {
                        $ref[$part] = [];
                    }
                    $ref = &$ref[$part];
                }
            }
            unset($ref);
        }
        return $raw;
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        $out = [];
        // Web servers expose SetEnv/fastcgi_param values in $_SERVER (sometimes with a REDIRECT_ prefix).
        foreach ($_SERVER as $k => $v) {
            $name = preg_replace('/^(?:REDIRECT_)+/', '', (string)$k) ?? '';
            if (str_starts_with($name, 'MEDIAWIKI_MCP_') && is_string($v)) {
                $out[$name] ??= $v;
            }
        }
        foreach (getenv() as $k => $v) {
            if (str_starts_with((string)$k, 'MEDIAWIKI_MCP_')) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
