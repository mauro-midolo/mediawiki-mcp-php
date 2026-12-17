<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Tests\Support\McpTestCase;

/** New single-page write tools and batch operations with confirmation. */
final class WriteToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->overrides = ['allow_write' => true];
    }

    public function testUpdateSection(): void
    {
        $rev = $this->wiki->lastRev('Caffè');
        $this->good('update-page-section', ['title' => 'Caffè', 'revision' => $rev, 'section' => 1, 'text' => "== Storia ==\nRiscritta.", 'reason' => 'r']);
        $text = $this->wiki->text('Caffè');
        $this->assertStringContainsString("== Storia ==\nRiscritta.\n== Preparazione ==", $text);
        $this->assertStringContainsString('Vedi [[Home]]', $text);
        $this->bad('update-page-section', ['title' => 'Caffè', 'revision' => $rev, 'section' => 1, 'text' => 'x', 'reason' => 'r'], [], 'stale revision');
        $this->bad('update-page-section', ['title' => 'Protetta', 'revision' => $this->wiki->lastRev('Protetta'), 'section' => 0, 'text' => 'x', 'reason' => 'r']);
    }

    public function testReplaceText(): void
    {
        $rev = $this->wiki->lastRev('Caffè');
        $base = ['title' => 'Caffè', 'revision' => $rev, 'reason' => 'r'];
        $this->assertStringContainsString('not found', $this->bad('replace-text', $base + ['search' => 'zzz', 'replace' => 'y']));
        $this->assertStringContainsString('expected 5', $this->bad('replace-text', $base + ['search' => 'caffè', 'replace' => 'tè', 'expectedCount' => 5]));
        $out = $this->good('replace-text', $base + ['search' => 'moka', 'replace' => 'caffettiera']);
        $this->assertSame(1, $out['replacements']);
        $this->assertStringContainsString('Con la caffettiera.', $this->wiki->text('Caffè'));
        $rev = $this->wiki->lastRev('Caffè');
        $out = $this->good('replace-text', ['revision' => $rev, 'search' => 'CAFFÈ', 'replace' => 'Kaffee', 'replaceAll' => true, 'caseSensitive' => false] + $base);
        $this->assertGreaterThan(1, $out['replacements']);
        $this->assertStringNotContainsStringIgnoringCase('caffè è', $this->wiki->text('Caffè'));
        $last = end($this->wiki->log);
        $this->assertSame((string)$rev, $last['params']['baserevid'], 'edit conflict protection');
        $this->assertArrayHasKey('basetimestamp', $last['params']);
    }

    public function testAddAndRemoveCategory(): void
    {
        $rev = $this->wiki->lastRev('Tè');
        $same = $this->good('add-category', ['title' => 'Tè', 'revision' => $rev, 'category' => 'Category:Bevande', 'reason' => 'r']);
        $this->assertTrue($same['unchanged']);
        $this->assertSame($rev, $this->wiki->lastRev('Tè'), 'no edit when already categorised');
        $this->good('add-category', ['title' => 'Tè', 'revision' => $rev, 'category' => 'Calde', 'sortKey' => 'Te', 'reason' => 'r']);
        $this->assertStringEndsWith('[[Categoria:Calde|Te]]', $this->wiki->text('Tè'), 'localised namespace name');
        $this->good('remove-category', ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'category' => 'Bevande', 'reason' => 'r']);
        $this->assertSame(['Categoria:Calde'], $this->wiki->categoriesOf('Tè'));
        $this->assertStringContainsString('template', $this->bad('remove-category', ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'category' => 'Bevande', 'reason' => 'r']));
    }

    public function testWriteNamespacePolicy(): void
    {
        $tpl = ['title' => 'Template:Infobox', 'revision' => $this->wiki->lastRev('Template:Infobox'), 'text' => 'x', 'reason' => 'r'];
        $this->assertStringContainsString('main namespace', $this->bad('append-page', $tpl));
        $this->good('append-page', $tpl, ['namespaces' => ['write' => [0, 10]]]);
    }

    public function testBatchPreviewAndUpdate(): void
    {
        $edits = [
            ['title' => 'Caffè', 'operation' => 'append', 'text' => "\nNota."],
            ['title' => 'tè', 'operation' => 'replace-text', 'search' => 'bevanda', 'replace' => 'infuso'],
            ['title' => 'Home', 'operation' => 'add-category', 'category' => 'Portali'],
            ['title' => 'Inesistente', 'operation' => 'append', 'text' => 'x'],
        ];
        $before = count($this->wiki->revisions);
        $preview = $this->good('batch-preview', ['edits' => $edits]);
        $this->assertFalse($preview['executed']);
        $this->assertSame(['changed', 'changed', 'unchanged', 'error'], array_column($preview['items'], 'status'));
        $this->assertStringContainsString('+ Nota.', $preview['items'][0]['diff']);
        $this->assertSame(['changed' => 2, 'unchanged' => 1, 'error' => 1, 'total' => 4], $preview['summary']);
        $this->assertNotNull($preview['ticket']);
        $this->assertSame($before, count($this->wiki->revisions), 'preview saves nothing');

        $readOnly = $this->good('batch-preview', ['edits' => $edits], ['allow_write' => false]);
        $this->assertNull($readOnly['ticket'], 'no ticket without edit permission');

        $noTicket = $this->good('batch-update', ['edits' => $edits, 'reason' => 'r']);
        $this->assertFalse($noTicket['executed'], 'without ticket batch-update only previews');
        $this->assertSame($before, count($this->wiki->revisions));

        $this->bad('batch-update', ['edits' => $edits, 'reason' => 'r', 'ticket' => $preview['ticket']]);
        $altered = $edits;
        $altered[0]['text'] = "\nAltro.";
        $this->assertStringContainsString('differ', $this->bad('batch-update', ['edits' => $altered, 'reason' => 'r', 'ticket' => $preview['ticket'], 'confirmed' => true]));

        $done = $this->good('batch-update', ['edits' => $edits, 'reason' => 'pulizia', 'ticket' => $preview['ticket'], 'confirmed' => true]);
        $this->assertTrue($done['executed']);
        $this->assertSame(['saved', 'saved', 'unchanged', 'error'], array_column($done['items'], 'status'));
        $this->assertStringEndsWith('Nota.', $this->wiki->text('Caffè'));
        $this->assertStringContainsString('infuso', $this->wiki->text('Tè'));
        $this->assertSame('[Wiki MCP] pulizia', $this->wiki->revisions[$this->wiki->lastRev('Tè')]['comment']);
        $this->bad('batch-update', ['edits' => $edits, 'reason' => 'r', 'ticket' => $preview['ticket'], 'confirmed' => true]);
    }

    public function testBatchTicketRejectedAfterConcurrentEdit(): void
    {
        $edits = [['title' => 'Caffè', 'operation' => 'append', 'text' => 'x']];
        $ticket = $this->good('batch-preview', ['edits' => $edits])['ticket'];
        $this->wiki->editPage('Caffè', fn ($t) => $t . ' concurrent');
        $this->assertStringContainsString('changed', $this->bad('batch-update', ['edits' => $edits, 'reason' => 'r', 'ticket' => $ticket, 'confirmed' => true]));
    }

    public function testBatchPartialFailure(): void
    {
        $edits = [['title' => 'Caffè', 'operation' => 'append', 'text' => 'x'], ['title' => 'Tè', 'operation' => 'append', 'text' => 'y']];
        $ticket = $this->good('batch-preview', ['edits' => $edits])['ticket'];
        $original = $this->wiki->rights;
        $wiki = $this->wiki;
        // Protect the second page after the preview; MediaWiki rejects that edit only.
        $this->wiki->pages['Tè']['protection'] = [['type' => 'edit', 'level' => 'sysop']];
        $out = $this->good('batch-update', ['edits' => $edits, 'reason' => 'r', 'ticket' => $ticket, 'confirmed' => true]);
        $this->assertSame(['saved', 'failed'], array_column($out['items'], 'status'));
        $this->assertStringContainsString('protectedpage', $out['items'][1]['error']);
        $this->assertSame($original, $wiki->rights);
    }

    public function testBatchCategories(): void
    {
        $add = $this->good('batch-add-category', ['titles' => ['Caffè', 'Tè', 'Home'], 'category' => 'Calde', 'reason' => 'r']);
        $this->assertSame(['unchanged', 'changed', 'changed'], array_column($add['items'], 'status'));
        $this->good('batch-add-category', ['titles' => ['Caffè', 'Tè', 'Home'], 'category' => 'Calde', 'reason' => 'r', 'ticket' => $add['ticket'], 'confirmed' => true]);
        $this->assertContains('Categoria:Calde', $this->wiki->categoriesOf('Home'));
        $remove = $this->good('batch-remove-category', ['titles' => ['Tè', 'Home'], 'category' => 'Calde', 'reason' => 'r']);
        $this->good('batch-remove-category', ['titles' => ['Tè', 'Home'], 'category' => 'Calde', 'reason' => 'r', 'ticket' => $remove['ticket'], 'confirmed' => true]);
        $this->assertNotContains('Categoria:Calde', $this->wiki->categoriesOf('Home'));
        $this->bad('batch-add-category', ['titles' => ['A', 'A'], 'category' => 'X', 'reason' => 'r']);
        $this->bad('batch-add-category', ['titles' => array_map(static fn ($i) => "P$i", range(1, 11)), 'category' => 'X', 'reason' => 'r']);
        $this->bad('batch-preview', ['edits' => [['title' => 'Caffè', 'operation' => 'append', 'text' => 'x'], ['title' => 'Caffè', 'operation' => 'append', 'text' => 'y']]]);
    }

    public function testBatchWriteRateLimitCountsItems(): void
    {
        $cfg = ['rate_limit' => ['writes_per_minute' => 2]];
        $msg = $this->bad('batch-add-category', ['titles' => ['Caffè', 'Tè', 'Home'], 'category' => 'Calde', 'reason' => 'r'], $cfg);
        $this->assertStringContainsString('rate limit', $msg);
    }

    public function testNoMassDeletionTool(): void
    {
        foreach ($this->toolNames($this->allowAll()) as $name) {
            $this->assertDoesNotMatchRegularExpression('/^batch-.*delete/', $name);
        }
    }

    public function testAuditLogForWrites(): void
    {
        $cfg = ['audit' => ['enabled' => true]];
        $this->good('append-page', ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'text' => 'Testo segreto', 'reason' => 'r'], $cfg);
        $files = glob($this->dir . '/storage/logs/audit-*.log') ?: [];
        $this->assertCount(1, $files);
        $log = (string)file_get_contents($files[0]);
        $this->assertStringContainsString('"tool":"append-page"', $log);
        $this->assertStringNotContainsString('Testo segreto', $log);
        $this->assertStringNotContainsString('203.0.113.9', $log);
        $this->assertStringNotContainsString(self::TOKEN, $log);
    }
}
