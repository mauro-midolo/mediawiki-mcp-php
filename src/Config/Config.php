<?php

declare(strict_types=1);

namespace MediaWikiMcp\Config;

use MediaWikiMcp\Auth\Permissions;

/**
 * Normalised, validated server configuration.
 *
 * The constructor accepts both the flat 1.0.0 format and the extended format
 * documented in config/config.example.php. Validation problems are collected
 * in errors() instead of throwing, so the diagnostics page can list them all.
 * Error messages never contain secret values.
 */
final class Config
{
    public const MODES = ['bearer', 'oauth', 'hybrid', 'none'];

    /** @var array<string, mixed> */
    private array $c;

    /** @var list<string> */
    private array $errors = [];

    /** @param array<string, mixed> $raw */
    public function __construct(array $raw, private readonly string $configDir)
    {
        $this->c = $this->normalise($raw);
        $this->validate();
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->c;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    public function bool(string $key): bool
    {
        return $this->get($key) === true;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key, $default);
        return is_int($v) ? $v : $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $v = $this->get($key, $default);
        return is_string($v) ? $v : $default;
    }

    /** @return array<mixed> */
    public function array(string $key): array
    {
        $v = $this->get($key, []);
        return is_array($v) ? $v : [];
    }

    public function configDir(): string
    {
        return $this->configDir;
    }

    public function mode(): string
    {
        return $this->string('mode');
    }

    public function api(): string
    {
        return $this->string('api');
    }

    public function endpoint(): string
    {
        return $this->string('endpoint');
    }

    /** Account name of the bot (the part of bot_user before "@"), or "" when anonymous. */
    public function account(): string
    {
        return $this->string('account');
    }

    public function hasBotLogin(): bool
    {
        return $this->string('bot_user') !== '' && $this->string('bot_password') !== '';
    }

    public function hasWikiIdentity(): bool
    {
        return $this->hasBotLogin() || $this->string('wiki_oauth_token') !== '';
    }

    /**
     * Server-wide permission ceiling derived from the allow_* switches and the
     * wiki identity. Anonymous wiki access is always read-only.
     *
     * @return list<string>
     */
    public function serverPermissions(): array
    {
        $p = [Permissions::READ];
        if (!$this->hasWikiIdentity()) {
            return $p;
        }
        if ($this->bool('allow_write')) {
            $p[] = Permissions::EDIT;
            $p[] = Permissions::MOVE;
            if ($this->bool('allow_restore')) {
                $p[] = Permissions::RESTORE;
            }
        }
        if ($this->bool('allow_upload')) {
            $p[] = Permissions::UPLOAD;
        }
        if ($this->bool('allow_delete')) {
            $p[] = Permissions::DELETE;
        }
        return $p;
    }

    /** @return list<string> */
    public function profilePermissions(string $profile): array
    {
        $profiles = $this->array('profiles');
        $perms = $profiles[$profile] ?? null;
        return is_array($perms) ? array_values(array_filter($perms, 'is_string')) : [];
    }

    /** Resolve a file that may live in the configuration directory or next to index.php (1.0.0 layout). */
    public function privateFile(string $name): ?string
    {
        $configured = $this->string('files.' . $name);
        $candidates = $configured !== '' ? [$configured] : [
            $this->configDir . '/' . $name,
            dirname(__DIR__) . '/' . $name,
        ];
        foreach ($candidates as $file) {
            if (is_file($file) && is_readable($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalise(array $raw): array
    {
        $d = self::defaults();
        $c = self::merge($d, $raw);

        // 1.0.0 flat keys -> extended structure.
        if (!isset($raw['oauth']) || !is_array($raw['oauth'])) {
            $c['oauth'] = $d['oauth'];
        }
        foreach (['issuer' => 'issuer'] as $flat => $nested) {
            if (is_string($raw[$flat] ?? null) && $raw[$flat] !== '' && ($c['oauth'][$nested] ?? '') === '') {
                $c['oauth'][$nested] = $raw[$flat];
            }
        }
        if (is_string($raw['client_id'] ?? null) && $raw['client_id'] !== '' && empty($c['oauth']['client_ids'])) {
            $c['oauth']['client_ids'] = [$raw['client_id']];
        }
        if (is_string($raw['subject'] ?? null) && $raw['subject'] !== '' && empty($c['oauth']['subjects'])) {
            $c['oauth']['subjects'] = [$raw['subject']];
        }
        if (($raw['trust_managed_proxy'] ?? false) === true && ($c['proxy']['mode'] ?? 'none') === 'none') {
            $c['proxy']['mode'] = 'managed_key';
        }
        if (is_string($raw['origin_host'] ?? null) && ($c['proxy']['origin_host'] ?? '') === '') {
            $c['proxy']['origin_host'] = $raw['origin_host'];
        }
        // A single legacy token keeps the 1.0.0 behaviour: every enabled tool, capped by allow_*.
        $tokens = is_array($c['tokens']) ? $c['tokens'] : [];
        if (is_string($raw['token_sha256'] ?? null) && $raw['token_sha256'] !== '') {
            array_unshift($tokens, ['name' => 'default', 'sha256' => $raw['token_sha256'], 'profile' => 'administrator']);
        }
        $c['tokens'] = array_values($tokens);
        $c['profiles'] = (is_array($raw['profiles'] ?? null) ? $raw['profiles'] : []) + Permissions::defaultProfiles();

        $botUser = is_string($c['bot_user']) ? $c['bot_user'] : '';
        $at = strrpos($botUser, '@');
        $c['account'] = $at === false ? '' : substr($botUser, 0, $at);

        foreach (['api', 'endpoint', 'bot_user', 'bot_password', 'wiki_oauth_token', 'secret_key'] as $k) {
            $c[$k] = is_string($c[$k] ?? null) ? trim($c[$k]) : '';
        }
        if ($c['storage_path'] === '' || !is_string($c['storage_path'])) {
            $c['storage_path'] = rtrim(sys_get_temp_dir(), '/\\') . '/mediawiki-mcp-'
                . substr(hash('sha256', $c['api'] . '|' . $c['endpoint'] . '|' . $this->configDir), 0, 16);
        }
        return $c;
    }

    private function validate(): void
    {
        $e = &$this->errors;
        if ($this->get('enabled') !== true) {
            $e[] = 'enabled must be true';
        }
        $loopback = $this->bool('http.allow_insecure_loopback');
        if (!self::validUrl($this->api(), $loopback) || !str_ends_with($this->api(), '/api.php')) {
            $e[] = 'api must be the HTTPS URL of api.php';
        }
        if (!self::validUrl($this->endpoint(), false)) {
            $e[] = 'endpoint must be the exact public HTTPS URL of this server';
        }
        $mode = $this->mode();
        if (!in_array($mode, self::MODES, true)) {
            $e[] = 'mode must be bearer, oauth, hybrid or none';
        }
        $botUser = $this->string('bot_user');
        if ($botUser !== '' && (!str_contains($botUser, '@') || $this->account() === '')) {
            $e[] = 'bot_user must use the Special:BotPasswords format Account@Application';
        }
        if (($botUser === '') !== ($this->string('bot_password') === '')) {
            $e[] = 'bot_user and bot_password must be set together';
        }
        if ($this->hasBotLogin() && $this->string('wiki_oauth_token') !== '') {
            $e[] = 'use either bot_user/bot_password or wiki_oauth_token, not both';
        }
        if ($mode === 'none' && $this->hasWikiIdentity()) {
            $e[] = 'mode none is only allowed for anonymous access to a public wiki';
        }
        if (in_array($mode, ['bearer', 'hybrid'], true)) {
            $tokens = $this->array('tokens');
            if ($tokens === []) {
                $e[] = 'bearer mode needs token_sha256 or at least one entry in tokens';
            }
            $names = [];
            foreach ($tokens as $i => $t) {
                if (!is_array($t) || !preg_match('/^[0-9a-f]{64}$/D', (string)($t['sha256'] ?? ''))) {
                    $e[] = "tokens[$i].sha256 must be a lowercase SHA-256 hex digest";
                    continue;
                }
                $name = (string)($t['name'] ?? '');
                if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $name) || isset($names[$name])) {
                    $e[] = "tokens[$i].name must be unique and use letters, digits, dot, dash or underscore";
                }
                $names[$name] = true;
                if (!isset($this->array('profiles')[(string)($t['profile'] ?? '')])) {
                    $e[] = "tokens[$i].profile is not a known profile";
                }
            }
        }
        if (in_array($mode, ['oauth', 'hybrid'], true)) {
            if (!preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/[A-Za-z0-9._~/-]*$#D', $this->string('oauth.issuer'))) {
                $e[] = 'oauth.issuer must be the exact HTTPS issuer identifier';
            }
            if ($this->array('oauth.client_ids') === [] || $this->array('oauth.subjects') === []) {
                $e[] = 'oauth.client_ids and oauth.subjects must not be empty (use "*" in subjects to allow any subject)';
            }
            if ($this->privateFile('issuer.pem') === null) {
                $e[] = 'issuer.pem with the pinned public key of the authorization server is missing';
            }
            if (!function_exists('openssl_verify')) {
                $e[] = 'the OpenSSL extension is required for OAuth';
            }
            foreach ($this->array('oauth.scope_profiles') as $scope => $profile) {
                if (!is_string($scope) || !isset($this->array('profiles')[$profile])) {
                    $e[] = 'oauth.scope_profiles must map scopes to known profiles';
                }
            }
        }
        foreach ($this->array('profiles') as $name => $perms) {
            if (!is_array($perms) || array_diff($perms, Permissions::ALL) !== []) {
                $e[] = "profile $name contains unknown permissions";
            }
        }
        $proxy = $this->string('proxy.mode');
        if (!in_array($proxy, ['none', 'managed_key', 'trusted_proxies'], true)) {
            $e[] = 'proxy.mode must be none, managed_key or trusted_proxies';
        }
        if ($proxy === 'managed_key' && $this->string('proxy.origin_host') === '') {
            $e[] = 'proxy.origin_host is required with the managed proxy key';
        }
        if ($proxy === 'trusted_proxies' && $this->array('proxy.trusted_proxies') === []) {
            $e[] = 'proxy.trusted_proxies must list the proxy addresses';
        }
        foreach (['namespaces.write'] as $k) {
            foreach ($this->array($k) as $ns) {
                if (!is_int($ns) || $ns < 0) {
                    $e[] = "$k must contain non-negative namespace numbers";
                }
            }
        }
        $read = $this->get('namespaces.read');
        if ($read !== null && (!is_array($read) || array_filter($read, static fn ($n) => !is_int($n)) !== [])) {
            $e[] = 'namespaces.read must be null or a list of namespace numbers';
        }
        $secret = $this->string('secret_key');
        if ($secret !== '' && !preg_match('/^[0-9a-f]{64,}$/D', $secret)) {
            $e[] = 'secret_key must be at least 64 hexadecimal characters';
        }
        if (!in_array($this->string('http.http_version'), ['1.1', '2', 'auto'], true)) {
            $e[] = 'http.http_version must be 1.1, 2 or auto';
        }
        if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)+$~D', $this->string('images_path'))) {
            $e[] = 'images_path must be an absolute path such as /images/';
        }
        foreach ($this->array('allowed_origins') as $o) {
            if (!is_string($o) || !preg_match('~^https?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$~D', $o)) {
                $e[] = 'allowed_origins must contain origins such as https://app.example.org';
            }
        }
        $d = $this->string('diagnostics.token_sha256');
        if ($this->bool('diagnostics.enabled') && !preg_match('/^[0-9a-f]{64}$/D', $d)) {
            $e[] = 'diagnostics.token_sha256 is required when diagnostics are enabled';
        }
        $limits = ['limits.max_list_limit' => [1, 500], 'limits.batch_max_items' => [1, 50], 'limits.batch_fetch_max_items' => [1, 50], 'limits.chunk_chars' => [1000, 100000],
            'limits.max_request_bytes' => [1024, 33554432], 'limits.max_response_bytes' => [65536, 67108864],
            'limits.max_upload_bytes' => [1, 104857600], 'http.timeout' => [1, 300], 'http.connect_timeout' => [1, 60],
            'retry.max_attempts' => [1, 6], 'ticket_ttl' => [30, 3600], 'cache.ttl' => [1, 86400]];
        foreach ($limits as $k => [$min, $max]) {
            $v = $this->get($k);
            if (!is_int($v) || $v < $min || $v > $max) {
                $e[] = "$k must be an integer between $min and $max";
            }
        }
    }

    public static function validUrl(string $url, bool $allowLoopbackHttp): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        if (preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/[a-zA-Z0-9._/-]*$~D', $url)) {
            return true;
        }
        return $allowLoopbackHttp
            && (bool)preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?/[a-zA-Z0-9._/-]*$~D', $url);
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'api' => '',
            'endpoint' => '',
            'bot_user' => '',
            'bot_password' => '',
            'wiki_oauth_token' => '',
            'mode' => 'bearer',
            'tokens' => [],
            'profiles' => [],
            'allow_write' => false,
            'allow_restore' => false,
            'allow_upload' => false,
            'allow_delete' => false,
            'oauth' => [
                'issuer' => '',
                'client_ids' => [],
                'subjects' => [],
                'scope_profiles' => ['wiki:read' => 'read-only'],
                'leeway' => 30,
                'resource_name' => 'MediaWiki MCP',
            ],
            'proxy' => [
                'mode' => 'none',
                'origin_host' => '',
                'trusted_proxies' => [],
            ],
            'allowed_hosts' => [],
            'allowed_origins' => [],
            'namespaces' => ['read' => null, 'write' => [0]],
            'tools' => ['enabled' => null, 'disabled' => []],
            'limits' => [
                'max_request_bytes' => 1048576,
                'max_response_bytes' => 2097152,
                'max_output_bytes' => 1048576,
                'max_list_limit' => 50,
                'chunk_chars' => 12000,
                'max_text_chars' => 120000,
                'max_upload_bytes' => 524288,
                'upload_types' => ['png', 'jpeg', 'pdf'],
                'max_download_bytes' => 524288,
                'batch_max_items' => 10,
                'batch_fetch_max_items' => 20,
            ],
            'http' => [
                'connect_timeout' => 4,
                'timeout' => 12,
                'http_version' => '1.1',
                'ca_file' => '',
                'connect_to' => [],
                'allow_insecure_loopback' => false,
            ],
            'retry' => ['max_attempts' => 3, 'base_delay_ms' => 400, 'max_delay_ms' => 4000],
            'maxlag' => 5,
            'rate_limit' => [
                'enabled' => true,
                'requests_per_minute' => 120,
                'writes_per_minute' => 20,
                'auth_failures_per_minute' => 20,
            ],
            'cache' => ['enabled' => false, 'ttl' => 60, 'siteinfo_ttl' => 3600],
            'storage_path' => '',
            'secret_key' => '',
            'audit' => ['enabled' => false, 'path' => '', 'hash_ip' => true, 'log_reads' => false],
            'diagnostics' => ['enabled' => false, 'token_sha256' => ''],
            'images_path' => '/images/',
            'ticket_ttl' => 300,
            'tools_page_size' => 0,
            'files' => [],
        ];
    }

    /**
     * Recursive merge for associative arrays; lists and scalars from $over replace $base.
     *
     * @param array<mixed> $base
     * @param array<mixed> $over
     * @return array<mixed>
     */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && !array_is_list($base[$k]) && !array_is_list($v)) {
                $base[$k] = self::merge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }
}
