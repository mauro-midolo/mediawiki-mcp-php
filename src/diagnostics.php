<?php

/*
 * MediaWiki MCP - optional diagnostics.
 *
 * CLI:  php diagnostics.php            (runs every check, no token needed)
 *       php diagnostics.php --offline  (skips network checks)
 * HTTP: disabled by default. Set diagnostics.enabled = true and
 *       diagnostics.token_sha256, then send "Authorization: Bearer <token>".
 *       Disable it again after use.
 *
 * The output never contains passwords, tokens, digests or secret keys.
 */

declare(strict_types=1);

ini_set('display_errors', '0');

require __DIR__ . '/bootstrap.php';

use MediaWikiMcp\Config\ConfigException;
use MediaWikiMcp\Config\ConfigLoader;
use MediaWikiMcp\Core\Diagnostics;
use MediaWikiMcp\Core\HttpRequest;
use MediaWikiMcp\Core\HttpResponse;
use MediaWikiMcp\Core\Json;
use MediaWikiMcp\Security\TransportGuard;

try {
    $config = ConfigLoader::load();
} catch (ConfigException) {
    $config = null;
}

if (PHP_SAPI === 'cli') {
    $report = (new Diagnostics($config))->run(!in_array('--offline', $argv ?? [], true));
    foreach ($report['checks'] as $c) {
        printf("[%-4s] %-26s %s\n", strtoupper($c['status']), $c['check'], $c['detail']);
    }
    printf("\n%d ok, %d info, %d warnings, %d failures\n", $report['summary']['ok'], $report['summary']['info'], $report['summary']['warn'], $report['summary']['fail']);
    exit($report['summary']['fail'] > 0 ? 1 : 0);
}

$headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex'];
$request = HttpRequest::fromGlobals($_SERVER, '');
if ($config === null || !$config->bool('diagnostics.enabled') || !preg_match('/^[0-9a-f]{64}$/D', $config->string('diagnostics.token_sha256'))) {
    HttpResponse::error(404, 'Not found', $headers)->send();
    exit;
}
$guard = (new TransportGuard($config))->check($request);
if ($guard !== null) {
    HttpResponse::error($guard[0], $guard[1], $headers)->send();
    exit;
}
if ($request->hasHeader('origin')) {
    HttpResponse::error(403, 'Server-to-server requests only.', $headers)->send();
    exit;
}
$auth = (string)$request->header('authorization');
if (!preg_match('/^Bearer ([A-Za-z0-9_.~+\/-]{32,512})$/D', $auth, $m) || !hash_equals($config->string('diagnostics.token_sha256'), hash('sha256', $m[1]))) {
    sleep(1);
    HttpResponse::error(401, 'Token required', $headers + ['WWW-Authenticate' => 'Bearer'])->send();
    exit;
}
$report = (new Diagnostics($config))->run(true);
(new HttpResponse(200, Json::encode($report), $headers + ['Content-Type' => 'application/json; charset=utf-8']))->send();
