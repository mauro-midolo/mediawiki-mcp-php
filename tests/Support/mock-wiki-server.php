<?php

/*
 * Router for "php -S" exposing MockWiki over loopback HTTP for end-to-end tests.
 * State is persisted between requests in the file named by MOCK_WIKI_STATE.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/src/bootstrap.php';

use MediaWikiMcp\Tests\Support\MockWiki;

$stateFile = (string)getenv('MOCK_WIKI_STATE');
$fh = fopen($stateFile, 'c+');
flock($fh, LOCK_EX);
$raw = stream_get_contents($fh);
$wiki = $raw ? unserialize($raw, ['allowed_classes' => [MockWiki::class]]) : new MockWiki();

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $headers[ucwords(strtolower(str_replace('_', '-', substr($k, 5))), '-')] = $v;
    }
}
$method = $_SERVER['REQUEST_METHOD'];
$body = $method === 'POST' ? (string)file_get_contents('php://input') : '';
if ($method === 'POST' && $body === '' && $_POST) {
    $body = http_build_query($_POST);
}
$result = $wiki->send($method, 'http://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'], $headers, $body);

ftruncate($fh, 0);
rewind($fh);
fwrite($fh, serialize($wiki));
flock($fh, LOCK_UN);
fclose($fh);

http_response_code($result->status ?: 500);
foreach ($result->headers as $k => $v) {
    header($k . ': ' . $v);
}
header('Content-Type: application/json');
echo $result->body;
