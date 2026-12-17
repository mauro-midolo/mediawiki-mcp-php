<?php

declare(strict_types=1);

/*
 * Shared bootstrap for the HTTP entry point, the diagnostics page and the tests.
 * No Composer autoloader is required at runtime: classes live under src/ and
 * follow PSR-4 with the MediaWikiMcp\ namespace prefix.
 */

if (!defined('MEDIAWIKI_MCP_VERSION')) {
    define('MEDIAWIKI_MCP_VERSION', '1.5.0');
}

if (!function_exists('mb_strlen')) {
    require_once __DIR__ . '/Core/mbstring-polyfill.php';
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'MediaWikiMcp\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
