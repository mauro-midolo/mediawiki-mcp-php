<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Unit;

use MediaWikiMcp\Tools\Catalog\CategoryTools;
use MediaWikiMcp\Tools\Catalog\PageTools;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tests\Support\McpTestCase;

final class WikitextHelpersTest extends McpTestCase
{
    private function context(): ToolContext
    {
        $app = $this->app();
        $config = $this->config();
        $storage = new \MediaWikiMcp\Core\Storage($config->string('storage_path'));
        $server = $app->server($config, $storage, new \MediaWikiMcp\Auth\Authenticator($config), null);
        return $server->contextFor(new \MediaWikiMcp\Auth\Principal('t', 'token', 'administrator', ['read', 'edit']), 'test');
    }

    public function testLiteralReplace(): void
    {
        $this->assertSame(['X b X', 2], PageTools::replace('a b a', 'a', 'X', true, true));
        $this->assertSame(['X b a', 2], PageTools::replace('a b a', 'a', 'X', false, true));
        $this->assertSame(['X b X', 2], PageTools::replace('A b a', 'a', 'X', true, false));
        $this->assertSame(['$1 (.*)', 2], PageTools::replace('(.*) (.*)', '(.*)', '$1', false, true), 'no regex semantics');
        $this->assertSame(['abc', 0], PageTools::replace('abc', 'z', 'y', true, true));
    }

    public function testCategoryLinksWithLocalisedPrefixes(): void
    {
        $c = $this->context();
        $text = "Testo\n[[Categoria:Bevande]]\n[[category: calde|x]]";
        $this->assertNull(CategoryTools::addCategory($c, $text, 'Bevande', null), 'already linked');
        $this->assertNull(CategoryTools::addCategory($c, $text, 'bevande', null), 'first letter is case-insensitive');
        $this->assertSame($text . "\n[[Categoria:Nuova|K]]", CategoryTools::addCategory($c, $text, 'Nuova', 'K'));
        $this->assertSame("Testo\n[[category: calde|x]]", CategoryTools::removeCategory($c, $text, 'Bevande'));
        $this->assertSame("Testo\n[[Categoria:Bevande]]", CategoryTools::removeCategory($c, $text, 'Calde'));
        $this->assertNull(CategoryTools::removeCategory($c, $text, 'Altro'));
        $this->assertSame('Inline  text', CategoryTools::removeCategory($c, 'Inline [[Category:foo_Bar]] text', 'Foo Bar'));
        $this->assertSame('Bevande', CategoryTools::bareName($c, 'Category:Bevande'));
        $this->assertSame('Bevande', CategoryTools::bareName($c, 'categoria: Bevande'));
    }

    public function testDiffToText(): void
    {
        $html = '<tr><td class="diff-lineno">Line 1:</td><td class="diff-lineno">Line 1:</td></tr>'
            . '<tr><td class="diff-marker"></td><td class="diff-deletedline"><div>old &amp; gone</div></td>'
            . '<td class="diff-marker"></td><td class="diff-addedline"><div>new <ins>text</ins></div></td></tr>';
        $this->assertSame("@@ Line 1:\n@@ Line 1:\n- old & gone\n+ new text", ToolContext::diffToText($html));
        $this->assertSame('', ToolContext::diffToText(''));
    }
}
