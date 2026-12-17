<?php

declare(strict_types=1);

namespace MediaWikiMcp\Auth;

use MediaWikiMcp\Config\Config;

/**
 * Turns the Authorization header into a Principal.
 *
 * - bearer: static tokens; only SHA-256 digests are stored in the configuration.
 * - oauth:  signed access tokens from a pinned authorization server.
 * - hybrid: static tokens first, then OAuth.
 * - none:   anonymous read-only access to a public wiki.
 */
final class Authenticator
{
    public function __construct(private readonly Config $config, private readonly ?\Closure $clock = null)
    {
    }

    public function authenticate(string $authorization): ?Principal
    {
        $mode = $this->config->mode();
        $server = $this->config->serverPermissions();
        if ($mode === 'none') {
            return new Principal('anonymous', 'anonymous', 'read-only', [Permissions::READ]);
        }
        if (!preg_match('/^Bearer ([A-Za-z0-9_.~+\/-]{32,12000}=*)$/D', $authorization, $m)) {
            return null;
        }
        $token = $m[1];
        if (in_array($mode, ['bearer', 'hybrid'], true)) {
            $p = $this->staticToken($token, $server);
            if ($p !== null || $mode === 'bearer') {
                return $p;
            }
        }
        return $this->oauth($token, $server);
    }

    /** @param list<string> $server */
    private function staticToken(string $token, array $server): ?Principal
    {
        $digest = hash('sha256', $token);
        $match = null;
        // Compare against every entry so timing does not reveal which entry matched.
        foreach ($this->config->array('tokens') as $entry) {
            if (is_array($entry) && is_string($entry['sha256'] ?? null) && hash_equals($entry['sha256'], $digest)) {
                $match ??= $entry;
            }
        }
        if ($match === null) {
            return null;
        }
        $profile = (string)$match['profile'];
        $perms = array_values(array_intersect($this->config->profilePermissions($profile), $server));
        $tools = isset($match['tools']) && is_array($match['tools']) ? array_values(array_filter($match['tools'], 'is_string')) : null;
        return new Principal((string)$match['name'], 'token', $profile, $perms, $tools);
    }

    /** @param list<string> $server */
    private function oauth(string $token, array $server): ?Principal
    {
        $validator = $this->validator();
        if ($validator === null) {
            return null;
        }
        $now = $this->clock ? ($this->clock)() : time();
        $claims = $validator->validate($token, $now);
        if ($claims === null) {
            return null;
        }
        $scopes = array_values(array_filter(explode(' ', (string)$claims['scope'])));
        $perms = [];
        $profiles = [];
        foreach ($this->config->array('oauth.scope_profiles') as $scope => $profile) {
            if (in_array($scope, $scopes, true)) {
                $profiles[] = $profile;
                $perms = array_merge($perms, $this->config->profilePermissions($profile));
            }
        }
        if ($perms === []) {
            return null;
        }
        $perms = array_values(array_unique(array_intersect($perms, $server)));
        return new Principal(substr((string)$claims['sub'], 0, 128), 'oauth', implode('+', $profiles), $perms, null, $scopes);
    }

    public function validator(): ?JwtValidator
    {
        $file = $this->config->privateFile('issuer.pem');
        $pem = $file !== null ? (string)file_get_contents($file) : '';
        if ($pem === '' || !function_exists('openssl_verify')) {
            return null;
        }
        $v = new JwtValidator(
            $pem,
            $this->config->string('oauth.issuer'),
            array_values(array_map('strval', $this->config->array('oauth.client_ids'))),
            array_values(array_map('strval', $this->config->array('oauth.subjects'))),
            $this->config->endpoint(),
            $this->config->int('oauth.leeway', 30),
        );
        return $v->hasKeys() ? $v : null;
    }

    /** Smallest configured scope that grants the permission, for insufficient_scope challenges. */
    public function scopeFor(string $permission): ?string
    {
        foreach ($this->config->array('oauth.scope_profiles') as $scope => $profile) {
            if (in_array($permission, $this->config->profilePermissions((string)$profile), true)) {
                return (string)$scope;
            }
        }
        return null;
    }
}
