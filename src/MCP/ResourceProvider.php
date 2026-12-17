<?php

declare(strict_types=1);

namespace MediaWikiMcp\MCP;

use MediaWikiMcp\Core\Json;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;

/**
 * MCP Resources and Resource Templates backed by the wiki.
 *
 * URIs use the mediawiki:// scheme; titles are percent-encoded with spaces
 * written as underscores, e.g. mediawiki://page/Main_Page.
 */
final class ResourceProvider
{
    /** @return list<array<string, mixed>> */
    public function resources(): array
    {
        return [
            ['uri' => 'mediawiki://site/info', 'name' => 'site-info', 'title' => 'Wiki information',
                'description' => 'Site name, MediaWiki version, main page, language and namespaces.', 'mimeType' => 'application/json'],
            ['uri' => 'mediawiki://site/statistics', 'name' => 'site-statistics', 'title' => 'Wiki statistics',
                'description' => 'Page, edit, file and user counts.', 'mimeType' => 'application/json'],
            ['uri' => 'mediawiki://site/recent-changes', 'name' => 'recent-changes', 'title' => 'Recent changes',
                'description' => 'The 20 latest edits and page creations in the main namespace.', 'mimeType' => 'application/json'],
            ['uri' => 'mediawiki://server/tools', 'name' => 'tool-catalog', 'title' => 'Tool catalog',
                'description' => 'Tools available to this client, grouped by category.', 'mimeType' => 'application/json'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        return [
            ['uriTemplate' => 'mediawiki://page/{title}', 'name' => 'page', 'title' => 'Page wikitext',
                'description' => 'Current wikitext of a page. Encode the title, spaces as underscores.', 'mimeType' => 'text/x-wiki'],
            ['uriTemplate' => 'mediawiki://revision/{revision}', 'name' => 'revision', 'title' => 'Revision wikitext',
                'description' => 'Wikitext of a revision ID.', 'mimeType' => 'text/x-wiki'],
            ['uriTemplate' => 'mediawiki://category/{category}', 'name' => 'category', 'title' => 'Category members',
                'description' => 'Up to 200 direct members of a category.', 'mimeType' => 'application/json'],
            ['uriTemplate' => 'mediawiki://file/{filename}', 'name' => 'file', 'title' => 'File metadata',
                'description' => 'Metadata of an uploaded file.', 'mimeType' => 'application/json'],
        ];
    }

    /**
     * @return list<array<string, mixed>> Resource contents.
     * @throws ToolError When the resource does not exist (mapped to a protocol error by the server).
     */
    public function read(string $uri, ToolContext $c): array
    {
        if (strlen($uri) > 2048 || !preg_match('~^mediawiki://([a-z-]+)/(.+)$~D', $uri, $m)) {
            throw new ResourceNotFound();
        }
        [$kind, $rest] = [$m[1], $m[2]];
        $max = $c->config->int('limits.max_text_chars', 120000);
        switch ($kind . '/' . ($kind === 'site' || $kind === 'server' ? $rest : '*')) {
            case 'site/info':
                $s = $c->api->siteInfo();
                $g = $s['general'];
                $ns = [];
                foreach ((array)($s['namespaces'] ?? []) as $n) {
                    if (is_array($n) && $c->canRead((int)$n['id'])) {
                        $ns[] = ['id' => $n['id'], 'name' => $n['name'] ?? '', 'canonical' => $n['canonical'] ?? null, 'content' => $n['content'] ?? false];
                    }
                }
                return [self::json($uri, ['siteName' => $g['sitename'] ?? null, 'mediawikiVersion' => $g['generator'] ?? null,
                    'mainPage' => $g['mainpage'] ?? null, 'language' => $g['lang'] ?? null, 'base' => $g['base'] ?? null,
                    'namespaces' => $ns])];
            case 'site/statistics':
                $q = $c->query(['meta' => 'siteinfo', 'siprop' => 'statistics']);
                return [self::json($uri, $q['statistics'] ?? new \stdClass())];
            case 'site/recent-changes':
                $c->checkReadNamespace(0);
                $q = $c->query(['list' => 'recentchanges', 'rcnamespace' => 0, 'rctype' => 'edit|new',
                    'rcprop' => 'title|ids|timestamp|user|comment', 'rclimit' => 20]);
                return [self::json($uri, ['changes' => $q['recentchanges'] ?? []])];
            case 'server/tools':
                $groups = [];
                foreach ($c->registry->visible($c->principal) as $t) {
                    $groups[$t->category][] = ['name' => $t->name, 'title' => $t->title, 'readOnly' => $t->isReadOnly()];
                }
                return [self::json($uri, $groups)];
            case 'page/*':
                $title = self::decodeTitle($rest);
                try {
                    $cur = $c->currentText($title);
                } catch (ToolError) {
                    throw new ResourceNotFound();
                }
                return [self::text($uri, $cur['text'], $max, ['revision' => $cur['revision'], 'title' => $cur['page']['title']])];
            case 'revision/*':
                if (!ctype_digit($rest) || strlen($rest) > 12) {
                    throw new ResourceNotFound();
                }
                $q = $c->query(['revids' => (int)$rest, 'prop' => 'revisions', 'rvprop' => 'ids|content', 'rvslots' => 'main']);
                $p = $q['pages'][0] ?? null;
                $text = $p['revisions'][0]['slots']['main']['content'] ?? null;
                if (!is_array($p) || !empty($q['badrevids']) || !is_string($text) || !$c->canRead((int)$p['ns'])) {
                    throw new ResourceNotFound();
                }
                return [self::text($uri, $text, $max, ['title' => $p['title']])];
            case 'category/*':
                $cat = self::decodeTitle($rest);
                $q = $c->query(['list' => 'categorymembers', 'cmtitle' => $c->titleIn($cat, 14), 'cmprop' => 'ids|title|type', 'cmlimit' => 200]);
                return [self::json($uri, ['members' => $c->filterReadable((array)($q['categorymembers'] ?? []))])];
            case 'file/*':
                $c->checkReadNamespace(6);
                $q = $c->query(['titles' => $c->titleIn(self::decodeTitle($rest), 6), 'prop' => 'imageinfo',
                    'iiprop' => 'url|size|mime|timestamp|sha1|user|mediatype']);
                $p = $q['pages'][0] ?? [];
                if (!is_array($p['imageinfo'][0] ?? null)) {
                    throw new ResourceNotFound();
                }
                return [self::json($uri, ['title' => $p['title'], 'file' => $p['imageinfo'][0]])];
        }
        throw new ResourceNotFound();
    }

    private static function decodeTitle(string $encoded): string
    {
        $title = str_replace('_', ' ', rawurldecode($encoded));
        if (
            $title === '' || mb_strlen($title) > 255 || !preg_match('/' . str_replace('/', '\/', Schema::TITLE_PATTERN) . '/u', $title)
            || preg_match('/[\x00-\x1f\x7f]/', $title)
        ) {
            throw new ResourceNotFound();
        }
        return $title;
    }

    private static function json(string $uri, mixed $data): array
    {
        return ['uri' => $uri, 'mimeType' => 'application/json', 'text' => Json::encode($data)];
    }

    private static function text(string $uri, string $text, int $max, array $meta): array
    {
        $truncated = mb_strlen($text) > $max;
        return ['uri' => $uri, 'mimeType' => 'text/x-wiki', 'text' => $truncated ? mb_substr($text, 0, $max) : $text,
            '_meta' => ['io.github.mediawiki-mcp/truncated' => $truncated] + $meta];
    }
}
