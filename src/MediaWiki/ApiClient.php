<?php

declare(strict_types=1);

namespace MediaWikiMcp\MediaWiki;

use MediaWikiMcp\Cache\FileCache;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Tools\ToolError;

/**
 * MediaWiki Action API client.
 *
 * - Logs in lazily with a bot password (or sends a MediaWiki OAuth 2 owner-only
 *   access token, or stays anonymous for public wikis).
 * - Retries safe reads with exponential backoff on timeouts, HTTP 429/5xx and
 *   maxlag. Writes are retried only after a maxlag rejection, which MediaWiki
 *   guarantees happened before any change.
 * - Caches read responses when the optional cache is enabled and invalidates
 *   the cache after every write.
 */
final class ApiClient
{
    private bool $loggedIn = false;
    /** @var array<string, mixed>|null */
    private ?array $userInfo = null;
    private ?string $csrf = null;
    /** @var array<string, mixed>|null */
    private ?array $siteInfo = null;
    /** @var list<string> */
    private array $warnings = [];
    public int $requests = 0;

    public function __construct(
        private readonly Config $config,
        private readonly HttpTransport $transport,
        private readonly ?FileCache $cache = null,
        private readonly string $cacheScope = '',
        private readonly ?\Closure $sleep = null,
    ) {
    }

    /**
     * Read-only request (action=query unless given). Safe to retry and to cache.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function read(array $params, bool $cacheable = true): array
    {
        $params += ['action' => 'query'];
        $key = '';
        if ($cacheable && $this->cache !== null && $this->cache->enabled()) {
            $key = hash('sha256', json_encode($params) ?: '');
            $hit = $this->cache->get($this->cacheScope, $key);
            if (is_array($hit)) {
                $this->warnings = [];
                return $hit;
            }
        }
        $this->ensureSession();
        $data = $this->call($params + $this->assertParams(), false);
        if ($key !== '') {
            $this->cache?->set($this->cacheScope, $key, $data, $this->config->int('cache.ttl', 60));
        }
        return $data;
    }

    /**
     * State-changing request with a CSRF token. Never retried after an ambiguous failure.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function write(string $action, array $params): array
    {
        if (!$this->config->hasWikiIdentity()) {
            throw new ToolError('Writes need a wiki account (bot password or OAuth token).');
        }
        $this->ensureSession();
        $params = ['action' => $action, 'token' => $this->csrfToken()] + $params + $this->assertParams();
        try {
            return $this->call($params, true);
        } finally {
            $this->cache?->invalidateAll();
        }
    }

    /** @return array<string, mixed> name, rights, groups of the wiki account. */
    public function userInfo(): array
    {
        if ($this->userInfo === null) {
            $this->loadSessionInfo();
        }
        return $this->userInfo ?? [];
    }

    public function csrfToken(): string
    {
        if ($this->csrf === null) {
            $this->loadSessionInfo();
        }
        if (!is_string($this->csrf) || strlen($this->csrf) < 5 || $this->csrf === '+\\') {
            throw new ToolError('Missing CSRF token.');
        }
        return $this->csrf;
    }

    /**
     * General site information, namespaces, aliases and extensions; cached longer.
     *
     * @return array<string, mixed>
     */
    public function siteInfo(): array
    {
        if ($this->siteInfo !== null) {
            return $this->siteInfo;
        }
        $key = 'siteinfo';
        $hit = $this->cache?->get('site', $key);
        if (is_array($hit)) {
            return $this->siteInfo = $hit;
        }
        $this->ensureSession();
        $q = $this->call(['action' => 'query', 'meta' => 'siteinfo',
            'siprop' => 'general|namespaces|namespacealiases|extensions'] + $this->assertParams(), false)['query'] ?? [];
        if (!is_array($q['general'] ?? null)) {
            throw new ToolError('Unexpected response. Check api.php and proxy filters.');
        }
        $this->siteInfo = $q;
        $this->cache?->set('site', $key, $q, $this->config->int('cache.siteinfo_ttl', 3600));
        return $q;
    }

    /** MediaWiki version as "1.43.0", or "" when unknown. */
    public function version(): string
    {
        $gen = (string)($this->siteInfo()['general']['generator'] ?? '');
        return preg_match('/MediaWiki ([0-9]+\.[0-9]+(?:\.[0-9]+)?)/', $gen, $m) ? $m[1] : '';
    }

    public function hasExtension(string $name): bool
    {
        foreach ((array)($this->siteInfo()['extensions'] ?? []) as $ext) {
            if (is_array($ext) && ($ext['name'] ?? null) === $name) {
                return true;
            }
        }
        return false;
    }

    /**
     * Downloads raw bytes with the wiki session (no redirects, size-capped by the transport).
     * Callers must validate the URL against the configured image path first.
     */
    public function download(string $url, int $maxBytes): string
    {
        $this->ensureSession();
        $headers = [];
        if ($this->config->string('wiki_oauth_token') !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->config->string('wiki_oauth_token');
        }
        $this->requests++;
        $res = $this->transport->send('GET', $url, $headers);
        if ($res->failed() || $res->status !== 200 || strlen($res->body) > $maxBytes) {
            throw new ToolError('File unavailable or changed. Fetch metadata again.');
        }
        return $res->body;
    }

    /** @return list<string> Warnings of the last uncached response. */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function ensureSession(): void
    {
        if ($this->loggedIn || !$this->config->hasBotLogin()) {
            return;
        }
        $tokens = $this->call(['action' => 'query', 'meta' => 'tokens', 'type' => 'login'], false, 'GET');
        $token = $tokens['query']['tokens']['logintoken'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new ToolError('Missing login token.');
        }
        $login = $this->call(['action' => 'login', 'lgname' => $this->config->string('bot_user'),
            'lgpassword' => $this->config->string('bot_password'), 'lgtoken' => $token], false);
        if (($login['login']['result'] ?? null) !== 'Success') {
            throw new ToolError('Bot login rejected. Check credentials, cookies and rate limits.');
        }
        if (($login['login']['lgusername'] ?? null) !== $this->config->account()) {
            throw new ToolError('Unexpected user.');
        }
        $this->loggedIn = true;
    }

    private function loadSessionInfo(): void
    {
        $this->ensureSession();
        $params = ['action' => 'query', 'meta' => 'userinfo', 'uiprop' => 'rights|groups'] + $this->assertParams();
        if ($this->config->hasWikiIdentity()) {
            $params['meta'] .= '|tokens';
            $params['type'] = 'csrf';
        }
        $q = $this->call($params, false)['query'] ?? [];
        $user = is_array($q['userinfo'] ?? null) ? $q['userinfo'] : [];
        if ($this->config->hasBotLogin() && ($user['name'] ?? '') !== $this->config->account()) {
            throw new ToolError('Unexpected bot identity.');
        }
        $this->userInfo = $user;
        $this->csrf = is_string($q['tokens']['csrftoken'] ?? null) ? $q['tokens']['csrftoken'] : null;
    }

    /** @return array<string, string> */
    private function assertParams(): array
    {
        return $this->config->hasWikiIdentity() ? ['assert' => 'user'] : [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(array $params, bool $write, string $method = 'POST'): array
    {
        $params = ['format' => 'json', 'formatversion' => '2'] + $params;
        $maxlag = $this->config->get('maxlag');
        if (is_int($maxlag) && $maxlag > 0) {
            $params['maxlag'] = $maxlag;
        }
        $multipart = false;
        foreach ($params as $k => $v) {
            if ($v instanceof \CURLStringFile) {
                $multipart = true;
            } elseif (is_bool($v)) {
                if ($v) {
                    $params[$k] = '1';
                } else {
                    unset($params[$k]);
                }
            } elseif (is_int($v)) {
                $params[$k] = (string)$v;
            }
        }
        $headers = [];
        $oauth = $this->config->string('wiki_oauth_token');
        if ($oauth !== '') {
            $headers['Authorization'] = 'Bearer ' . $oauth;
        }
        $api = $this->config->api();
        $url = $method === 'GET' ? $api . '?' . http_build_query($params) : $api;
        $body = $method === 'GET' ? '' : ($multipart ? $params : http_build_query($params));
        if ($method === 'POST' && !$multipart) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }

        $attempts = $this->config->int('retry.max_attempts', 3);
        for ($attempt = 1;; $attempt++) {
            $this->requests++;
            $res = $this->transport->send($method, $url, $headers, $body);
            $retryable = false;
            $delay = null;
            if ($res->failed()) {
                if ($res->error === HttpResult::ERR_TOO_LARGE) {
                    throw new ToolError('MediaWiki response exceeds the configured size limit. Request fewer items.');
                }
                if ($res->error === HttpResult::ERR_PROXY) {
                    throw new ToolError('Outbound proxy refused CONNECT. Check hosting restrictions.');
                }
                if ($res->error === HttpResult::ERR_TLS) {
                    throw new ToolError('TLS verification of the wiki failed. Check the certificate and CA bundle.');
                }
                if ($write) {
                    throw new ToolError('Unknown outcome. Check history before retrying.');
                }
                $retryable = in_array($res->error, [HttpResult::ERR_TIMEOUT, HttpResult::ERR_CONNECT], true);
                $error = new ToolError('cURL error ' . $res->errno . ' (' . $res->error . ')');
            } else {
                $data = json_decode($res->body, true);
                $code = is_array($data) ? ($data['error']['code'] ?? null) : null;
                if ($code === 'maxlag') {
                    $retryable = true;
                    $delay = $res->retryAfter() ?? 1;
                    $error = new ApiException('maxlag');
                } elseif ($res->status !== 200) {
                    $retryable = !$write && in_array($res->status, [429, 502, 503, 504], true);
                    $delay = $res->retryAfter();
                    if ($write && $res->status >= 500) {
                        throw new ToolError('Unknown outcome. Check history before retrying.');
                    }
                    $error = new ToolError("API HTTP {$res->status}. Check URL, access and redirects.");
                } elseif (is_string($code)) {
                    throw new ApiException($code);
                } elseif (!is_array($data)) {
                    throw new ToolError('Expected JSON from api.php.');
                } else {
                    $this->collectWarnings($data);
                    return $data;
                }
            }
            if (!$retryable || $attempt >= $attempts) {
                throw $error;
            }
            $this->pause($attempt, $delay);
        }
    }

    /** @param array<string, mixed> $data */
    private function collectWarnings(array $data): void
    {
        $this->warnings = [];
        foreach ((array)($data['warnings'] ?? []) as $module => $w) {
            $text = is_array($w) ? ($w['warnings'] ?? $w['*'] ?? '') : $w;
            if (is_string($text) && $text !== '') {
                $this->warnings[] = $module . ': ' . mb_substr($text, 0, 300);
            }
        }
    }

    private function pause(int $attempt, ?int $retryAfter): void
    {
        $base = $this->config->int('retry.base_delay_ms', 400);
        $max = $this->config->int('retry.max_delay_ms', 4000);
        $ms = $retryAfter !== null ? $retryAfter * 1000 : $base * (2 ** ($attempt - 1)) + random_int(0, 100);
        $ms = min($ms, $max);
        if ($this->sleep !== null) {
            ($this->sleep)($ms);
        } else {
            usleep($ms * 1000);
        }
    }
}
