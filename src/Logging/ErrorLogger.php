<?php

declare(strict_types=1);

namespace MediaWikiMcp\Logging;

use MediaWikiMcp\Security\Redactor;

/** Writes operator-facing diagnostics to the PHP error log, scrubbed of credentials. */
final class ErrorLogger
{
    /** @var (\Closure(string): void)|null Test hook. */
    public static ?\Closure $sink = null;

    public static function log(string $message, ?\Throwable $e = null): void
    {
        $line = '[mediawiki-mcp] ' . $message;
        if ($e !== null) {
            $line .= ': ' . get_class($e) . ' ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
        }
        $line = Redactor::scrub($line);
        if (self::$sink !== null) {
            (self::$sink)($line);
            return;
        }
        error_log($line);
    }
}
