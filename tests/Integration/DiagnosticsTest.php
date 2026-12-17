<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Core\Diagnostics;
use MediaWikiMcp\Core\Json;
use MediaWikiMcp\Tests\Support\McpTestCase;

final class DiagnosticsTest extends McpTestCase
{
    private function run1(array $overrides = []): array
    {
        return (new Diagnostics($this->config($overrides), fn () => $this->wiki))->run(true);
    }

    private function find(array $report, string $check): array
    {
        foreach ($report['checks'] as $c) {
            if ($c['check'] === $check) {
                return $c;
            }
        }
        $this->fail("check $check missing");
    }

    public function testHealthyInstallation(): void
    {
        $r = $this->run1($this->allowAll());
        $this->assertSame(0, $r['summary']['fail'], Json::encode($r));
        $this->assertSame('ok', $this->find($r, 'config.valid')['status']);
        $this->assertSame('ok', $this->find($r, 'mediawiki.auth')['status']);
        $this->assertStringContainsString('ExampleBot', $this->find($r, 'mediawiki.auth')['detail']);
        $this->assertStringContainsString('1.43.1', $this->find($r, 'mediawiki.version')['detail']);
        $this->assertStringContainsString('administrator', $this->find($r, 'mcp.tools')['detail']);
    }

    public function testReportsProblemsWithoutSecrets(): void
    {
        $this->wiki->rights = ['read'];
        $r = $this->run1($this->allowAll() + ['bot_password' => 'Very-Secret-Password', 'secret_key' => '']);
        $json = Json::encode($r);
        $this->assertStringNotContainsString('Very-Secret-Password', $json);
        $this->assertStringNotContainsString(hash('sha256', self::TOKEN), $json);
        $this->assertSame('fail', $this->find($r, 'mediawiki.auth')['status'], 'wrong password');
        $this->assertSame('warn', $this->find($r, 'config.secret_key')['status']);

        $r = $this->run1($this->allowAll());
        $this->assertSame('warn', $this->find($r, 'mediawiki.rights')['status'], 'switches without matching wiki rights');
        $this->assertStringContainsString("edit needs 'edit'", $this->find($r, 'mediawiki.rights')['detail']);
    }

    public function testInvalidAndMissingConfiguration(): void
    {
        $r = $this->run1(['enabled' => false, 'api' => 'http://insecure.example/api.php']);
        $this->assertSame('fail', $this->find($r, 'config.valid')['status']);
        $missing = (new Diagnostics(null))->run(false);
        $this->assertSame('fail', $this->find($missing, 'configuration')['status']);
        $this->assertSame('ok', $this->find($missing, 'php.version')['status']);
    }
}
