<?php

/*
 * MediaWiki MCP server - HTTP entry point.
 *
 * Upload the contents of src/ to a directory such as /mcp/ and place your
 * configuration in ../config/config.php (recommended) or next to this file
 * as config.php (1.0.0 layout). See docs/INSTALLATION.md.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/bootstrap.php';

use MediaWikiMcp\Core\Application;
use MediaWikiMcp\Core\HttpRequest;
use MediaWikiMcp\Logging\ErrorLogger;

$limit = 33554433;
$body = (string)file_get_contents('php://input', false, null, 0, $limit);
$request = HttpRequest::fromGlobals($_SERVER, $body, array_map('strval', array_filter($_GET, 'is_scalar')));

try {
    $response = Application::fromEnvironment()->handle($request);
} catch (Throwable $e) {
    ErrorLogger::log('Unhandled error', $e);
    $response = MediaWikiMcp\Core\HttpResponse::error(500, 'Internal error', ['Cache-Control' => 'no-store']);
}
$response->send();
