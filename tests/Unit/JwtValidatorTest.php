<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Unit;

use MediaWikiMcp\Auth\JwtValidator;
use PHPUnit\Framework\TestCase;

/** Port and extension of the 1.0.0 tests/oauth.php checks, with ephemeral keys. */
final class JwtValidatorTest extends TestCase
{
    private static \OpenSSLAsymmetricKey $key;
    private static string $pem;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            self::markTestSkipped('OpenSSL cannot generate keys (set OPENSSL_CONF).');
        }
        self::$key = $key;
        self::$pem = openssl_pkey_get_details($key)['key'];
    }

    private static function enc(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function token(array $claims, array $header = ['alg' => 'RS256'], ?\OpenSSLAsymmetricKey $key = null): string
    {
        $body = self::enc((string)json_encode($header)) . '.' . self::enc((string)json_encode($claims));
        openssl_sign($body, $sig, $key ?? self::$key, OPENSSL_ALGO_SHA256);
        return $body . '.' . self::enc($sig);
    }

    private function validator(array $subjects = ['owner'], ?string $pem = null): JwtValidator
    {
        return new JwtValidator($pem ?? self::$pem, 'https://issuer.example/', ['client'], $subjects, 'resource');
    }

    private function claims(): array
    {
        return ['iss' => 'https://issuer.example/', 'sub' => 'owner', 'aud' => 'resource', 'azp' => 'client',
            'exp' => time() + 60, 'iat' => time(), 'scope' => 'wiki:read'];
    }

    public function testLegacyClaimMatrix(): void
    {
        $v = $this->validator();
        foreach (
            [[], ['iss' => 'other'], ['sub' => 'other'], ['aud' => 'other'], ['azp' => 'other'], ['exp' => time() - 1],
            ['scope' => 5], ['nbf' => time() + 120], ['iat' => time() + 600]] as $change
        ) {
            $token = $this->token(array_merge($this->claims(), $change));
            $this->assertSame($change === [], $v->validate($token) !== null, json_encode($change) ?: '');
            [$h, $p] = explode('.', $token);
            $this->assertNull($v->validate($h . '.' . $p . '.' . self::enc('bad')), 'bad signature');
        }
    }

    public function testAudienceArrayClientIdClaimAndWildcardSubject(): void
    {
        $claims = array_merge($this->claims(), ['aud' => ['other', 'resource'], 'sub' => 'someone']);
        unset($claims['azp']);
        $claims['client_id'] = 'client';
        $this->assertNull($this->validator()->validate($this->token($claims)));
        $this->assertNotNull($this->validator(['*'])->validate($this->token($claims)));
    }

    public function testRejectsAlgorithmConfusionAndCriticalHeaders(): void
    {
        $v = $this->validator();
        $this->assertNull($v->validate($this->token($this->claims(), ['alg' => 'none'])));
        $this->assertNull($v->validate($this->token($this->claims(), ['alg' => 'HS256'])));
        $this->assertNull($v->validate($this->token($this->claims(), ['alg' => 'RS256', 'crit' => ['x']])));
        $this->assertNull($v->validate($this->token($this->claims(), ['alg' => 'RS256', 'typ' => 'id_token'])));
        $this->assertNotNull($v->validate($this->token($this->claims(), ['alg' => 'RS256', 'typ' => 'at+jwt'])));
        $this->assertNull($v->validate('not.a.jwt!'));
        $this->assertNull($v->validate(str_repeat('a', 12001)));
    }

    public function testKeyRotationWithMultipleKeys(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($other);
        $otherPem = openssl_pkey_get_details($other)['key'];
        $token = $this->token($this->claims(), ['alg' => 'RS256'], $other);
        $this->assertNull($this->validator()->validate($token));
        $this->assertNotNull($this->validator(['owner'], self::$pem . "\n" . $otherPem)->validate($token));
    }

    public function testWeakKeysAreIgnored(): void
    {
        $weak = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($weak);
        $this->assertFalse($this->validator(['owner'], openssl_pkey_get_details($weak)['key'])->hasKeys());
    }
}
