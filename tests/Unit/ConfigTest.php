<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Unit;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Config\ConfigLoader;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private function base(array $extra = []): array
    {
        return array_replace_recursive([
            'enabled' => true,
            'api' => 'https://wiki.example.org/w/api.php',
            'endpoint' => 'https://wiki.example.org/mcp/index.php',
            'bot_user' => 'ExampleBot@MCP',
            'bot_password' => 'x',
            'mode' => 'bearer',
            'token_sha256' => str_repeat('a', 64),
        ], $extra);
    }

    public function testLegacyFlatConfigurationIsValid(): void
    {
        $c = new Config($this->base(['trust_managed_proxy' => true, 'origin_host' => 'origin.example.org', 'issuer' => 'https://issuer.example/',
            'client_id' => 'client', 'subject' => 'owner']), '/tmp');
        $this->assertSame([], $c->errors());
        $this->assertSame('ExampleBot', $c->account());
        $this->assertSame('managed_key', $c->string('proxy.mode'));
        $this->assertSame('origin.example.org', $c->string('proxy.origin_host'));
        $this->assertSame(['client'], $c->array('oauth.client_ids'));
        $this->assertSame(['owner'], $c->array('oauth.subjects'));
        $this->assertSame('default', $c->array('tokens')[0]['name']);
        $this->assertSame('administrator', $c->array('tokens')[0]['profile']);
    }

    public function testServerPermissionCeiling(): void
    {
        $c = new Config($this->base(), '/tmp');
        $this->assertSame([Permissions::READ], $c->serverPermissions());
        $c = new Config($this->base(['allow_restore' => true]), '/tmp');
        $this->assertSame([Permissions::READ], $c->serverPermissions(), 'restore needs allow_write');
        $c = new Config($this->base(['allow_write' => true, 'allow_restore' => true, 'allow_upload' => true, 'allow_delete' => true]), '/tmp');
        $this->assertEqualsCanonicalizing(Permissions::ALL, $c->serverPermissions());
        $anon = new Config($this->base(['bot_user' => '', 'bot_password' => '', 'allow_write' => true]), '/tmp');
        $this->assertSame([Permissions::READ], $anon->serverPermissions(), 'anonymous access is read-only');
    }

    public function testValidationErrors(): void
    {
        $cases = [
            ['enabled' => false],
            ['api' => 'http://wiki.example.org/w/api.php'],
            ['api' => 'https://wiki.example.org/w/index.php'],
            ['endpoint' => 'https://wiki.example.org/mcp?x=1'],
            ['mode' => 'magic'],
            ['bot_user' => 'NoAppName'],
            ['bot_password' => ''],
            ['token_sha256' => 'abc'],
            ['mode' => 'none'],
            ['secret_key' => 'short'],
            ['namespaces' => ['write' => [-1]]],
            ['limits' => ['max_list_limit' => 0]],
            ['proxy' => ['mode' => 'trusted_proxies']],
            ['allowed_origins' => ['not a url']],
            ['diagnostics' => ['enabled' => true]],
            ['tokens' => [['name' => 'bad name', 'sha256' => str_repeat('b', 64), 'profile' => 'read-only']]],
            ['tokens' => [['name' => 'x', 'sha256' => str_repeat('b', 64), 'profile' => 'nope']]],
            ['profiles' => ['custom' => ['fly']]],
            ['mode' => 'oauth'],
        ];
        foreach ($cases as $case) {
            $this->assertNotSame([], (new Config($this->base($case), '/tmp'))->errors(), json_encode($case) ?: '');
        }
    }

    public function testErrorsNeverContainSecrets(): void
    {
        $c = new Config($this->base(['bot_password' => 'TopSecret123', 'token_sha256' => 'TopSecretToken']), '/tmp');
        $this->assertStringNotContainsString('TopSecret', implode(' ', $c->errors()));
    }

    public function testAnonymousPublicWikiWithModeNone(): void
    {
        $c = new Config($this->base(['bot_user' => '', 'bot_password' => '', 'mode' => 'none', 'token_sha256' => '']), '/tmp');
        $this->assertSame([], $c->errors());
        $this->assertFalse($c->hasWikiIdentity());
    }

    public function testLoopbackHttpOnlyWhenExplicitlyAllowed(): void
    {
        $this->assertNotSame([], (new Config($this->base(['api' => 'http://127.0.0.1:8080/api.php']), '/tmp'))->errors());
        $this->assertSame([], (new Config($this->base(['api' => 'http://127.0.0.1:8080/api.php', 'http' => ['allow_insecure_loopback' => true]]), '/tmp'))->errors());
        $this->assertNotSame([], (new Config($this->base(['api' => 'http://wiki.example.org/api.php', 'http' => ['allow_insecure_loopback' => true]]), '/tmp'))->errors());
    }

    public function testEnvironmentOverrides(): void
    {
        $raw = ConfigLoader::applyEnv(['api' => 'https://a.example/api.php'], [
            'MEDIAWIKI_MCP_API' => 'https://b.example/w/api.php',
            'MEDIAWIKI_MCP_ENABLED' => 'true',
            'MEDIAWIKI_MCP_CACHE_TTL' => '120',
            'MEDIAWIKI_MCP_CACHE_ENABLED' => 'yes',
            'MEDIAWIKI_MCP_ALLOW_WRITE' => '0',
            'MEDIAWIKI_MCP_UNKNOWN' => 'ignored',
        ]);
        $this->assertSame('https://b.example/w/api.php', $raw['api']);
        $this->assertTrue($raw['enabled']);
        $this->assertEquals(['ttl' => 120, 'enabled' => true], $raw['cache']);
        $this->assertFalse($raw['allow_write']);
        $this->assertArrayNotHasKey('unknown', $raw);
    }

    public function testLoaderUsesConfigFileFromEnvironment(): void
    {
        $file = sys_get_temp_dir() . '/mcp-config-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, '<?php return ' . var_export($this->base(), true) . ';');
        try {
            $c = ConfigLoader::load(['MEDIAWIKI_MCP_CONFIG' => $file, 'MEDIAWIKI_MCP_BOT_PASSWORD' => 'from-env']);
            $this->assertSame('from-env', $c->string('bot_password'));
            $this->assertSame(dirname($file), $c->configDir());
        } finally {
            unlink($file);
        }
    }

    public function testCustomProfilesAndTokens(): void
    {
        $c = new Config($this->base(['token_sha256' => '', 'profiles' => ['reviewer' => ['read', 'edit']],
            'tokens' => [['name' => 'r', 'sha256' => str_repeat('c', 64), 'profile' => 'reviewer']]]), '/tmp');
        $this->assertSame([], $c->errors());
        $this->assertSame(['read', 'edit'], $c->profilePermissions('reviewer'));
        $this->assertSame(['read'], $c->profilePermissions('read-only'));
    }
}
