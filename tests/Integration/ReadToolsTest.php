<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Tests\Support\McpTestCase;

/** New read-only tools (pages, search, categories, history, files, maintenance, templates). */
final class ReadToolsTest extends McpTestCase
{
    public function testPageTools(): void
    {
        $info = $this->good('get-page-info', ['title' => 'Caffè']);
        $this->assertTrue($info['exists']);
        $this->assertSame($this->wiki->lastRev('Caffè'), $info['revision']);
        $this->assertSame('Bob', $info['lastEdit']['user']);
        $this->assertFalse($this->good('get-page-info', ['title' => 'Inesistente'])['exists']);
        $this->assertTrue($this->good('get-page-info', ['title' => 'Espresso'])['redirect']);

        $sections = $this->good('get-page-sections', ['title' => 'Caffè'])['sections'];
        $this->assertSame(['Storia', 'Preparazione'], array_column($sections, 'heading'));
        $section = $this->good('get-page-section', ['title' => 'Caffè', 'section' => 2]);
        $this->assertStringStartsWith('== Preparazione ==', $section['text']);
        $this->assertSame('', $this->good('get-page-section', ['title' => 'Caffè', 'section' => 0])['text']);
        $this->bad('get-page-section', ['title' => 'Caffè', 'section' => 9]);

        $preview = $this->good('preview-edit', ['title' => 'Tè', 'text' => "Il tè verde.\n[[Categoria:Bevande]]"]);
        $this->assertTrue($preview['changed']);
        $this->assertStringContainsString('+ Il tè verde.', $preview['diff']);
        $this->assertSame($this->wiki->lastRev('Tè'), $preview['baseRevision']);
        $this->assertStringContainsString('- Il tè è una bevanda.', $preview['diff']);
        $new = $this->good('preview-edit', ['title' => 'Pagina nuova', 'text' => 'Contenuto']);
        $this->assertFalse($new['exists']);
        $this->assertStringContainsString('+ Contenuto', $new['diff']);
        $sec = $this->good('preview-edit', ['title' => 'Caffè', 'section' => 1, 'text' => "== Storia ==\nNuova storia."]);
        $this->assertStringContainsString('+ Nuova storia.', $sec['diff']);
        $this->assertStringNotContainsString('Preparazione', $sec['diff']);

        $random = $this->good('get-random-page', ['count' => 3]);
        $this->assertCount(3, $random['items']);
        $this->assertNotContains('Espresso', array_column($random['items'], 'title'), 'redirects excluded');

        $related = $this->good('get-related-pages', ['title' => 'Caffè']);
        $this->assertSame('categories', $related['method']);
        $this->assertSame('Tè', $related['items'][0]['title']);
        $this->wiki->extensions = ['CirrusSearch'];
        $this->assertSame('morelike', $this->good('get-related-pages', ['title' => 'Caffè'])['method']);
        $this->wiki->extensions = [];

        $links = $this->good('get-page-links', ['title' => 'Caffè']);
        $this->assertEqualsCanonicalizing(['Home', 'Assente'], array_column($links['items'], 'title'));
        $paged = $this->good('get-page-links', ['title' => 'Caffè', 'limit' => 1]);
        $this->assertCount(1, $paged['items']);
        $this->assertNotNull($paged['nextCursor']);
        $this->assertCount(1, $this->good('get-page-links', ['title' => 'Caffè', 'limit' => 1, 'cursor' => $paged['nextCursor']])['items']);
        $this->assertSame([['url' => 'https://example.org/coffee']], $this->good('get-external-links', ['title' => 'Caffè'])['items']);
        $this->assertSame(['Espresso'], array_column($this->good('get-redirects', ['title' => 'Caffè'])['items'], 'title'));
        $this->assertSame(['Caffè/Storia'], array_column($this->good('get-subpages', ['title' => 'Caffè'])['items'], 'title'));
        $this->bad('get-page-links', ['title' => 'Inesistente']);
    }

    public function testSearchTools(): void
    {
        $adv = $this->good('advanced-search', ['query' => 'bevanda', 'namespaces' => [0], 'what' => 'text']);
        $this->assertContains('Caffè', array_column($adv['items'], 'title'));
        $this->assertStringNotContainsString('<span', $adv['items'][0]['snippet']);
        $this->assertSame('default', $adv['backend']);
        $this->assertStringContainsString('CirrusSearch', $this->bad('advanced-search', ['query' => 'x', 'sort' => 'last_edit_desc']));
        $this->assertStringContainsString('CirrusSearch', $this->bad('advanced-search', ['query' => 'x', 'intitle' => 'y']));
        $this->wiki->extensions = ['CirrusSearch'];
        $this->good('advanced-search', ['query' => 'bevanda', 'sort' => 'last_edit_desc', 'incategory' => 'Categoria:Bevande']);
        $q = end($this->wiki->requests);
        $this->assertStringContainsString('incategory:"Bevande"', $q['srsearch']);
        $this->assertSame('last_edit_desc', $q['srsort']);
        $this->wiki->extensions = [];

        $this->assertSame(['Template:Infobox'], array_column($this->good('search-by-namespace', ['query' => 'table', 'namespace' => 10])['items'], 'title'));
        $this->assertContains('Caffè', array_column($this->good('search-in-content', ['query' => 'moka', 'exactPhrase' => true])['items'], 'title'));
        $byCat = $this->good('search-by-category', ['category' => 'Bevande', 'query' => 'caff']);
        $this->assertSame(['Caffè'], array_column($byCat['items'], 'title'));
        $this->assertSame('categorymembers', $byCat['backend']);
        $byAuthor = $this->good('search-by-author', ['user' => 'Bob']);
        $this->assertSame(['Caffè'], array_unique(array_column($byAuthor['items'], 'title')));
        $created = $this->good('search-by-author', ['user' => 'Alice', 'createdOnly' => true]);
        $this->assertContains('Tè', array_column($created['items'], 'title'));

        $all = $this->good('search-by-date', ['from' => '2026-01-01', 'to' => '2026-12-31']);
        $this->assertNotEmpty($all['items']);
        $this->assertSame('modified', $all['mode']);
        $this->assertSame('created', $this->good('search-by-date', ['from' => '2026-01-01', 'mode' => 'created'])['mode']);
        $this->bad('search-by-date', ['from' => '2026-12-31', 'to' => '2026-01-01']);
        $this->bad('search-by-date', ['from' => 'yesterday']);
    }

    public function testCategoryTools(): void
    {
        $tree = $this->good('get-category-tree', ['category' => 'Cibo', 'depth' => 3]);
        $this->assertSame('Category:Cibo', $tree['tree']['title']);
        $this->assertSame('Categoria:Bevande', $tree['tree']['subcategories'][0]['title']);
        $this->assertSame('Categoria:Calde', $tree['tree']['subcategories'][0]['subcategories'][0]['title']);
        $this->assertFalse($tree['truncated']);
        $this->assertTrue($this->good('get-category-tree', ['category' => 'Cibo', 'maxNodes' => 1])['truncated']);
        $this->wiki->editPage('Categoria:Bevande', fn ($t) => $t . "\n[[Categoria:Calde]]");
        $cyclic = $this->good('get-category-tree', ['category' => 'Bevande', 'depth' => 4]);
        $this->assertNotEmpty($cyclic['tree']['subcategories']);

        $empty = array_column($this->good('get-empty-categories', ['limit' => 50])['items'], 'title');
        $this->assertContains('Categoria:Vuota', $empty);
        $this->assertNotContains('Categoria:Bevande', $empty);
        $this->assertSame('Uncategorizedpages', $this->good('get-uncategorized-pages')['report']);
        $this->assertSame('Uncategorizedtemplates', $this->good('get-uncategorized-pages', ['kind' => 'templates'])['report']);
    }

    public function testHistoryTools(): void
    {
        $first = $this->wiki->pages['Caffè']['revs'][0];
        $rev = $this->good('get-revision', ['revision' => $first]);
        $this->assertSame('Caffè', $rev['title']);
        $this->assertStringNotContainsString('Aggiunta', $rev['text']);
        $this->assertSame($this->wiki->lastRev('Caffè'), $rev['currentRevision']);
        $this->bad('get-revision', ['revision' => 999999]);
        $contribs = $this->good('get-user-contributions', ['user' => 'Alice', 'limit' => 2]);
        $this->assertCount(2, $contribs['items']);
        $this->assertNotNull($contribs['nextCursor']);
        $people = $this->good('get-page-contributors', ['title' => 'Caffè']);
        $this->assertEqualsCanonicalizing(['Alice', 'Bob'], array_column($people['items'], 'name'));
        $this->assertSame(1, $people['anonymousContributors']);
        $rc = $this->good('get-recent-changes', ['limit' => 2]);
        $this->assertCount(2, $rc['changes']);
        $this->assertNotNull($rc['nextCursor']);
    }

    public function testFileTools(): void
    {
        $files = $this->good('list-files');
        $this->assertContains('Logo.png', array_column($files['items'], 'name'));
        $this->assertSame(['Logo.png'], array_column($this->good('list-files', ['mime' => 'image/png'])['items'], 'name'));
        $this->bad('list-files', ['sort' => 'timestamp', 'prefix' => 'L']);
        $this->assertSame('image/png', $this->good('get-file-history', ['filename' => 'File:Logo.png'])['items'][0]['mime']);
        $this->bad('get-file-history', ['filename' => 'Nessuno.png']);
        $this->assertSame('Unusedimages', $this->good('get-unused-files')['report']);
    }

    public function testMaintenanceTools(): void
    {
        foreach (
            ['get-short-pages' => 'Shortpages', 'get-long-pages' => 'Longpages', 'get-double-redirects' => 'DoubleRedirects',
            'get-broken-redirects' => 'BrokenRedirects', 'get-dead-end-pages' => 'Deadendpages', 'get-unused-categories' => 'Unusedcategories'] as $tool => $report
        ) {
            $this->assertSame($report, $this->good($tool)['report'], $tool);
        }
        $stats = $this->good('get-wiki-statistics');
        $this->assertSame('MediaWiki 1.43.1', $stats['mediawikiVersion']);
        $this->assertSame(4, $stats['statistics']['articles']);
        $this->wiki->disabledReports = ['Deadendpages'];
        $this->assertStringContainsString('disabled', $this->bad('get-dead-end-pages'));
        $health = $this->good('get-wiki-health', ['sampleSize' => 10]);
        $this->assertContains('Deadendpages', $health['unavailable']);
        $this->assertArrayHasKey('orphanPages', $health['indicators']);
        $this->assertNotEmpty($health['notes']);
    }

    public function testTemplateTools(): void
    {
        $this->assertSame(['Template:Infobox'], array_column($this->good('list-templates')['items'], 'title'));
        $tpl = $this->good('get-template', ['template' => 'Infobox']);
        $this->assertStringContainsString('{{{name}}}', $tpl['text']);
        $this->assertNull($tpl['templateData']);
        $this->wiki->extensions = ['TemplateData'];
        $this->assertSame(['name'], $this->good('get-template', ['template' => 'Template:Infobox'])['templateData']['paramOrder']);
        $this->assertSame(['Template:Infobox'], array_column($this->good('get-page-templates', ['title' => 'Caffè'])['items'], 'title'));
        $this->assertSame(['Caffè'], array_column($this->good('get-template-usage', ['template' => 'Infobox'])['items'], 'title'));
        $this->assertSame('a EXPANDED(Infobox) b', $this->good('expand-templates', ['text' => 'a {{Infobox|name=x}} b', 'title' => 'Caffè'])['text']);
    }

    public function testBatchFetch(): void
    {
        $out = $this->good('batch-fetch', ['titles' => ['Caffè', 'tè', 'Inesistente', 'Privata2'], 'maxChars' => 100]);
        $byReq = array_column($out['items'], null, 'requested');
        $this->assertTrue($byReq['Caffè']['exists']);
        $this->assertTrue($byReq['Caffè']['truncated']);
        $this->assertSame(100, mb_strlen($byReq['Caffè']['text']));
        $this->assertSame('Tè', $byReq['tè']['title'], 'normalised titles are matched');
        $this->assertFalse($byReq['Inesistente']['exists']);
        $this->bad('batch-fetch', ['titles' => array_map(static fn ($i) => "P$i", range(1, 21))]);
    }

    public function testNamespaceReadPolicy(): void
    {
        $cfg = ['namespaces' => ['read' => [0, 14]]];
        $this->bad('fetch', ['id' => 'Template:Infobox'], $cfg);
        $this->bad('get-template', ['template' => 'Infobox'], $cfg);
        $this->bad('list-pages', ['namespace' => 10], $cfg);
        $this->good('fetch', ['id' => 'Caffè'], $cfg);
        $this->bad('list-files', [], ['namespaces' => ['read' => [0]]]);
        $members = array_column($this->good('get-category-members', ['category' => 'Bevande'], ['namespaces' => ['read' => [14]]])['items'], 'title');
        $this->assertSame(['Categoria:Calde'], $members, 'members outside readable namespaces are filtered');
    }

    public function testDisabledToolsAreHidden(): void
    {
        $names = $this->toolNames(['tools' => ['disabled' => ['get-wiki-health', 'fetch']]]);
        $this->assertNotContains('get-wiki-health', $names);
        $this->assertNotContains('fetch', $names);
        $this->assertSame(-32602, $this->call('fetch', ['id' => 'Tè'], ['tools' => ['disabled' => ['fetch']]])['error']['code']);
        $this->assertSame(['search', 'fetch'], array_values(array_intersect(['search', 'fetch'], $this->toolNames(['tools' => ['enabled' => ['search', 'fetch']]]))));
        $this->assertCount(2, $this->toolNames(['tools' => ['enabled' => ['search', 'fetch']]]));
    }
}
