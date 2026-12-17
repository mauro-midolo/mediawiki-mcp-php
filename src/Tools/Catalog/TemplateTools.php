<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\MediaWiki\ApiException;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Template discovery, documentation and expansion. */
final class TemplateTools extends ToolGroup
{
    private const CAT = 'templates';

    public function __construct(private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $template = Schema::title(255, 'Template name with or without the Template: prefix.');

        $this->tool(
            $r,
            self::CAT,
            'list-templates',
            'List templates',
            'List pages in the Template namespace by prefix.' . self::MORE,
            ['prefix' => Schema::title()] + $this->paging($this->max),
            [],
            $this->listTemplates(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-template',
            'Read template',
            'Read the wikitext of a template and its TemplateData parameter documentation when the TemplateData extension is installed.',
            ['template' => $template, 'part' => Schema::part()],
            ['template'],
            $this->getTemplate(...),
            Permissions::READ,
            ['output' => Schema::out(['title' => ['type' => 'string'], 'text' => ['type' => 'string'],
            'templateData' => ['type' => ['object',
            'null']]])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-page-templates',
            'Templates on page',
            'List templates (and other pages) transcluded by a page.' . self::MORE,
            ['title' => Schema::title(), 'namespace' => Schema::namespace('Default 10 (Template).')] + $this->paging($this->max),
            ['title'],
            $this->pageTemplates(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-template-usage',
            'Template usage',
            'List pages that transclude a template.' . self::MORE,
            ['template' => $template, 'namespace' => Schema::namespace()] + $this->paging($this->max),
            ['template'],
            $this->usage(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'expand-templates',
            'Expand templates',
            'Expand templates and parser functions in wikitext and return the resulting wikitext. title sets the page context for magic words.',
            ['text' => Schema::text(20000, 'Wikitext to expand.'), 'title' => Schema::title(), 'part' => Schema::part()],
            ['text'],
            $this->expand(...),
            Permissions::READ,
            ['output' => Schema::out(['text' => ['type' => 'string'], 'part' => ['type' => 'integer'],
            'parts' => ['type' => 'integer']])]
        );
    }

    private function listTemplates(array $a, ToolContext $c): array
    {
        $c->checkReadNamespace(10);
        $params = ['list' => 'allpages', 'apnamespace' => 10, 'aplimit' => $c->limit($a)];
        if (isset($a['prefix'])) {
            $params['apprefix'] = $c->stripNamespace($a['prefix'], 10);
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [(array)($d['query']['allpages'] ?? []), []]);
    }

    private function getTemplate(array $a, ToolContext $c): array
    {
        $title = $c->titleIn($a['template'], 10);
        $cur = $c->currentText($title);
        $data = null;
        $notice = null;
        if ($c->api->hasExtension('TemplateData')) {
            try {
                $td = $c->api->read(['action' => 'templatedata', 'titles' => $cur['page']['title'], 'redirects' => 1]);
                foreach ((array)($td['pages'] ?? []) as $page) {
                    if (is_array($page)) {
                        $data = array_intersect_key($page, array_flip(['description', 'params', 'paramOrder', 'format', 'sets']));
                        break;
                    }
                }
            } catch (ApiException $e) {
                $notice = 'TemplateData unavailable: ' . $e->getMessage();
            }
        }
        $chunk = $c->chunk($cur['text'], (int)($a['part'] ?? 1));
        return ['title' => $cur['page']['title'], 'revision' => $cur['revision'], 'templateData' => $data,
            'notice' => $notice] + $chunk;
    }

    private function pageTemplates(array $a, ToolContext $c): array
    {
        $p = $c->page($a['title']);
        if (isset($p['missing'])) {
            throw new ToolError('Page missing.');
        }
        return $c->paginate(
            ['pageids' => $p['pageid'], 'prop' => 'templates', 'tllimit' => $c->limit($a),
            'tlnamespace' => $a['namespace'] ?? 10],
            (string)($a['cursor'] ?? ''),
            static fn (array $d) => [$c->filterReadable((array)($d['query']['pages'][0]['templates'] ?? [])), []]
        ) + ['title' => $p['title']];
    }

    private function usage(array $a, ToolContext $c): array
    {
        $params = ['list' => 'embeddedin', 'eititle' => $c->titleIn($a['template'], 10), 'eilimit' => $c->limit($a)];
        if (isset($a['namespace'])) {
            $c->checkReadNamespace((int)$a['namespace']);
            $params['einamespace'] = $a['namespace'];
        }
        return $c->paginate(
            $params,
            (string)($a['cursor'] ?? ''),
            static fn (array $d) => [$c->filterReadable((array)($d['query']['embeddedin'] ?? [])), []]
        );
    }

    private function expand(array $a, ToolContext $c): array
    {
        $params = ['action' => 'expandtemplates', 'text' => $a['text'], 'prop' => 'wikitext'];
        if (isset($a['title'])) {
            $p = $c->page($a['title']);
            $params['title'] = $p['title'];
        }
        $out = $c->api->read($params)['expandtemplates'] ?? [];
        $text = $out['wikitext'] ?? null;
        if (!is_string($text)) {
            throw new ToolError('Template expansion unavailable on this MediaWiki version.');
        }
        return $c->chunk($text, (int)($a['part'] ?? 1));
    }
}
