<?php

declare(strict_types=1);

namespace MediaWikiMcp\Core;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Auth\Principal;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\MCP\Server;
use MediaWikiMcp\MediaWiki\ApiClient;
use MediaWikiMcp\MediaWiki\CurlTransport;
use MediaWikiMcp\MediaWiki\HttpTransport;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/**
 * Installation self-check. Reports versions, extensions, configuration
 * problems, HTTPS/TLS reachability of the wiki, authentication and
 * permissions. Never outputs passwords, tokens, digests or secret keys.
 */
final class Diagnostics
{
    /** @var list<array{check: string, status: string, detail: string}> */
    private array $results = [];

    /** @param (\Closure(Config): HttpTransport)|null $transportFactory */
    public function __construct(private readonly ?Config $config, private readonly ?\Closure $transportFactory = null)
    {
    }

    /** @return array{summary: array<string, int>, checks: list<array{check: string, status: string, detail: string}>} */
    public function run(bool $network = true): array
    {
        $this->environment();
        if ($this->config === null) {
            $this->add('configuration', 'fail', 'No configuration file found (config/config.php or config.php).');
            return $this->report();
        }
        $this->configuration($this->config);
        if ($network && $this->config->api() !== '') {
            $this->connectivity($this->config);
            $this->wiki($this->config);
        }
        $this->mcp($this->config);
        return $this->report();
    }

    private function add(string $check, string $status, string $detail): void
    {
        $this->results[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
    }

    private function report(): array
    {
        $summary = ['ok' => 0, 'info' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($this->results as $r) {
            $summary[$r['status']]++;
        }
        return ['summary' => $summary, 'checks' => $this->results];
    }

    private function environment(): void
    {
        $this->add('php.version', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'fail', 'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . '); 8.1 or later is required.');
        $this->add('server.version', 'info', 'MediaWiki MCP ' . MEDIAWIKI_MCP_VERSION . '; MCP protocol versions ' . implode(', ', Server::supportedVersions()) . '.');
        foreach (['curl' => 'fail', 'json' => 'fail', 'openssl' => 'warn', 'mbstring' => 'info'] as $ext => $missing) {
            $loaded = extension_loaded($ext);
            $why = ['curl' => 'required for MediaWiki requests', 'json' => 'required', 'openssl' => 'required for OAuth mode and TLS',
                'mbstring' => 'optional, a fallback is included'][$ext];
            $this->add('php.extension.' . $ext, $loaded ? 'ok' : $missing, ($loaded ? 'Loaded' : 'Missing') . " ($why).");
        }
        if (function_exists('curl_version')) {
            $v = curl_version();
            $this->add('php.curl', 'info', 'libcurl ' . ($v['version'] ?? '?') . ', TLS ' . ($v['ssl_version'] ?? '?')
                . (defined('CURL_HTTP_VERSION_2TLS') && (($v['features'] ?? 0) & CURL_VERSION_HTTP2) ? ', HTTP/2 available' : ', HTTP/2 not available'));
        }
        $this->add(
            'php.display_errors',
            in_array(strtolower((string)ini_get('display_errors')), ['0', 'off', '', 'stderr'], true) || PHP_SAPI === 'cli' ? 'ok' : 'warn',
            'display_errors should be off on public servers (index.php disables it at runtime).'
        );
    }

    private function configuration(Config $c): void
    {
        $errors = $c->errors();
        $this->add('config.valid', $errors === [] ? 'ok' : 'fail', $errors === [] ? 'Configuration is valid.' : implode('; ', $errors));
        $this->add('config.mode', 'info', 'Client authentication: ' . $c->mode() . '; static tokens: ' . count($c->array('tokens'))
            . '; wiki identity: ' . ($c->hasBotLogin() ? 'bot password' : ($c->string('wiki_oauth_token') !== '' ? 'OAuth owner-only token' : 'anonymous')) . '.');
        $switches = [];
        foreach (['allow_write', 'allow_upload', 'allow_restore', 'allow_delete'] as $k) {
            $switches[] = $k . '=' . ($c->bool($k) ? 'on' : 'off');
        }
        $this->add('config.permissions', 'info', implode(', ', $switches) . '; server ceiling: ' . implode(', ', $c->serverPermissions()) . '.');
        $this->add('config.secret_key', $c->string('secret_key') !== '' ? 'ok' : 'warn', $c->string('secret_key') !== ''
            ? 'A dedicated signing key is configured.' : 'No secret_key: a key is generated in storage. Configure secret_key for stable signatures, especially on shared temp directories.');
        $storage = new Storage($c->string('storage_path'));
        $this->add('storage', $storage->isUsable() ? 'ok' : 'warn', $storage->isUsable()
            ? 'Storage directory is writable' . (str_starts_with($c->string('storage_path'), rtrim(sys_get_temp_dir(), '/\\')) ? ' (system temp directory; prefer a private path).' : '.')
            : 'Storage directory is not writable: rate limits, single-use tickets, cache and audit log are unavailable.');
        $this->add('config.rate_limit', $c->bool('rate_limit.enabled') ? 'ok' : 'warn', $c->bool('rate_limit.enabled')
            ? sprintf('%d requests/min, %d writes/min, %d auth failures/min.', $c->int('rate_limit.requests_per_minute'), $c->int('rate_limit.writes_per_minute'), $c->int('rate_limit.auth_failures_per_minute'))
            : 'Rate limiting is disabled.');
        $this->add('config.cache', 'info', $c->bool('cache.enabled') ? 'Cache enabled, TTL ' . $c->int('cache.ttl') . ' s.' : 'Cache disabled.');
        $this->add('config.audit', 'info', $c->bool('audit.enabled') ? 'Audit log enabled.' : 'Audit log disabled.');
        $this->add('config.proxy', 'info', 'Proxy mode: ' . $c->string('proxy.mode') . '; allowed origins: ' . count($c->array('allowed_origins')) . '.');
        $this->add('config.http', 'info', 'HTTP ' . $c->string('http.http_version') . ', timeout ' . $c->int('http.timeout') . ' s, retries ' . $c->int('retry.max_attempts') . '.');
        if (is_file(dirname(__DIR__) . '/config.php')) {
            $this->add('config.location', 'warn', 'config.php is next to index.php (1.0.0 layout). Prefer config/config.php outside the web root.');
        }
        if (!is_file(dirname(__DIR__) . '/.htaccess')) {
            $this->add('files.htaccess', 'warn', 'src/.htaccess is missing; on Apache it blocks access to everything except the entry points.');
        }
    }

    private function connectivity(Config $c): void
    {
        if ($this->transportFactory !== null || !function_exists('curl_init')) {
            return;
        }
        $host = (string)parse_url($c->api(), PHP_URL_HOST);
        $ch = curl_init();
        $opts = [CURLOPT_URL => $c->api() . '?action=query&meta=siteinfo&format=json&formatversion=2', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CERTINFO => true,
            CURLOPT_CONNECTTIMEOUT => $c->int('http.connect_timeout', 4), CURLOPT_TIMEOUT => $c->int('http.timeout', 12),
            CURLOPT_USERAGENT => 'MediaWikiMCP-PHP/' . MEDIAWIKI_MCP_VERSION . ' diagnostics'];
        if ($c->string('http.ca_file') !== '') {
            $opts[CURLOPT_CAINFO] = $c->string('http.ca_file');
        }
        if ($c->array('http.connect_to') !== []) {
            $opts[CURLOPT_CONNECT_TO] = array_values($c->array('http.connect_to'));
        }
        curl_setopt_array($ch, $opts);
        $start = microtime(true);
        $body = curl_exec($ch);
        $ms = (int)round((microtime(true) - $start) * 1000);
        if ($body === false) {
            $this->add('network.https', 'fail', "Cannot reach $host over HTTPS: cURL error " . curl_errno($ch) . ' (' . curl_strerror(curl_errno($ch)) . ').');
            return;
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->add('network.https', $status === 200 ? 'ok' : 'fail', "HTTPS to $host answered $status in $ms ms"
            . ($status >= 300 && $status < 400 ? ' (redirect: set api to the final URL).' : '.'));
        $certs = curl_getinfo($ch, CURLINFO_CERTINFO);
        $expire = is_array($certs) && isset($certs[0]['Expire date']) ? strtotime((string)$certs[0]['Expire date']) : false;
        if ($expire !== false && str_starts_with($c->api(), 'https://')) {
            $days = (int)floor(($expire - time()) / 86400);
            $this->add('network.tls', $days > 14 ? 'ok' : ($days >= 0 ? 'warn' : 'fail'), "Certificate verified; expires in $days days.");
        } elseif (str_starts_with($c->api(), 'https://')) {
            $this->add('network.tls', 'ok', 'Certificate verified (expiry not reported by this cURL build).');
        }
    }

    private function wiki(Config $c): void
    {
        $transport = $this->transportFactory !== null ? ($this->transportFactory)($c) : new CurlTransport($c);
        $api = new ApiClient($c, $transport);
        try {
            $version = $api->version();
            $old = $version !== '' && version_compare($version, '1.35', '<');
            $this->add('mediawiki.version', $old ? 'warn' : 'ok', 'MediaWiki ' . ($version ?: 'unknown')
                . ($old ? '; versions before 1.35 are not supported by every tool.' : '.'));
            $ext = array_values(array_filter(['CirrusSearch', 'TemplateData'], [$api, 'hasExtension']));
            $this->add('mediawiki.extensions', 'info', $ext ? 'Detected: ' . implode(', ', $ext) . '.' : 'CirrusSearch and TemplateData not detected; related tools use fallbacks.');
        } catch (ToolError $e) {
            $login = str_contains($e->getMessage(), 'login') || str_contains($e->getMessage(), 'Unexpected user');
            $this->add($login ? 'mediawiki.auth' : 'mediawiki.api', 'fail', ($login ? 'Wiki login failed: ' : 'api.php query failed: ') . $e->getMessage());
            return;
        }
        if (!$c->hasWikiIdentity()) {
            $this->add('mediawiki.auth', 'info', 'Anonymous access (no wiki account configured).');
            return;
        }
        try {
            $user = $api->userInfo();
            $rights = (array)($user['rights'] ?? []);
            $this->add('mediawiki.auth', isset($user['anon']) ? 'fail' : 'ok', isset($user['anon']) ? 'The wiki session is anonymous.' : 'Logged in as ' . ($user['name'] ?? '?') . '.');
            $missing = [];
            foreach ($c->serverPermissions() as $perm) {
                foreach (Permissions::WIKI_RIGHTS[$perm] as $right) {
                    if (!in_array($right, $rights, true)) {
                        $missing[] = "$perm needs '$right'";
                    }
                }
            }
            $relevant = array_values(array_intersect(['read', 'edit', 'createpage', 'move', 'upload', 'delete', 'writeapi'], $rights));
            $this->add('mediawiki.rights', $missing === [] ? 'ok' : 'warn', 'Rights: ' . implode(', ', $relevant) . '.'
                . ($missing ? ' Enabled switches without wiki rights: ' . implode('; ', $missing) . '.' : ''));
        } catch (ToolError $e) {
            $this->add('mediawiki.auth', 'fail', $e->getMessage());
        }
    }

    private function mcp(Config $c): void
    {
        if (!$c->isValid()) {
            return;
        }
        $registry = ToolRegistry::create($c);
        $server = $c->serverPermissions();
        $profiles = [];
        foreach (array_keys($c->array('profiles')) as $profile) {
            $p = new Principal('diagnostics', 'token', (string)$profile, array_values(array_intersect($c->profilePermissions((string)$profile), $server)));
            $profiles[] = $profile . ': ' . count($registry->visible($p));
        }
        $this->add('mcp.tools', 'info', count($registry->all()) . ' tools implemented; visible per profile with current switches: ' . implode(', ', $profiles) . '.');
        $disabled = array_filter(array_keys($registry->all()), fn ($n) => !$registry->isEnabled($n));
        if ($disabled) {
            $this->add('mcp.disabled', 'info', 'Disabled by configuration: ' . implode(', ', $disabled) . '.');
        }
    }
}
