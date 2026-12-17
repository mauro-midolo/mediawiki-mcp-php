<?php

declare(strict_types=1);

namespace MediaWikiMcp\Auth;

/**
 * Validates RS256 access tokens issued by a pinned, dedicated authorization
 * server (OAuth 2.1 resource server role, RFC 9068 style claims).
 *
 * Keys are never fetched over the network: issuer.pem holds one or more PEM
 * public keys or certificates, which also allows key rotation.
 */
final class JwtValidator
{
    /** @var list<\OpenSSLAsymmetricKey> */
    private array $keys = [];

    /**
     * @param list<string> $clientIds
     * @param list<string> $subjects "*" allows any subject.
     */
    public function __construct(
        string $pem,
        private readonly string $issuer,
        private readonly array $clientIds,
        private readonly array $subjects,
        private readonly string $audience,
        private readonly int $leeway = 30,
    ) {
        preg_match_all('/-----BEGIN (?:PUBLIC KEY|CERTIFICATE|RSA PUBLIC KEY)-----.+?-----END (?:PUBLIC KEY|CERTIFICATE|RSA PUBLIC KEY)-----/s', $pem, $m);
        foreach ($m[0] as $block) {
            $key = @openssl_pkey_get_public($block);
            if ($key === false) {
                continue;
            }
            $info = openssl_pkey_get_details($key);
            if (is_array($info) && $info['type'] === OPENSSL_KEYTYPE_RSA && $info['bits'] >= 2048) {
                $this->keys[] = $key;
            }
        }
    }

    public function hasKeys(): bool
    {
        return $this->keys !== [];
    }

    /**
     * @return array<string, mixed>|null The verified claims, or null when the token is not acceptable.
     */
    public function validate(string $jwt, ?int $now = null): ?array
    {
        $now ??= time();
        if (strlen($jwt) > 12000 || !preg_match('/^([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)$/D', $jwt, $m)) {
            return null;
        }
        $header = json_decode((string)self::b64($m[1]), true, 12);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256' || isset($header['crit'])) {
            return null;
        }
        if (isset($header['typ']) && !in_array(strtolower((string)$header['typ']), ['jwt', 'at+jwt', 'application/at+jwt'], true)) {
            return null;
        }
        $sig = self::b64($m[3]);
        if ($sig === false || $sig === '') {
            return null;
        }
        $verified = false;
        foreach ($this->keys as $key) {
            if (openssl_verify($m[1] . '.' . $m[2], $sig, $key, OPENSSL_ALGO_SHA256) === 1) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            return null;
        }
        $p = json_decode((string)self::b64($m[2]), true, 16);
        if (!is_array($p)) {
            return null;
        }
        $client = $p['azp'] ?? $p['client_id'] ?? null;
        $ok = ($p['iss'] ?? null) === $this->issuer
            && is_string($p['sub'] ?? null)
            && (in_array('*', $this->subjects, true) || in_array($p['sub'], $this->subjects, true))
            && is_string($client) && in_array($client, $this->clientIds, true)
            && in_array($this->audience, (array)($p['aud'] ?? []), true)
            && is_int($p['exp'] ?? null) && $p['exp'] > $now
            && is_int($p['iat'] ?? null) && $p['iat'] <= $now + $this->leeway
            && (!array_key_exists('nbf', $p) || (is_int($p['nbf']) && $p['nbf'] <= $now + $this->leeway))
            && is_string($p['scope'] ?? null);
        return $ok ? $p : null;
    }

    private static function b64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
