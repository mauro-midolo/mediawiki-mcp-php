<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolDefinition;
use MediaWikiMcp\Tools\ToolRegistry;

/** Base class for a category of tools. */
abstract class ToolGroup
{
    protected const MORE = ' Pass nextCursor as cursor with the same filters to continue.';

    abstract public function register(ToolRegistry $r): void;

    /**
     * @param array<string, array<string, mixed>> $props
     * @param list<string> $required
     * @param array{destructive?: bool, idempotent?: bool, legacy?: bool, output?: array<string, mixed>|null} $opts
     */
    protected function tool(
        ToolRegistry $r,
        string $category,
        string $name,
        string $title,
        string $description,
        array $props,
        array $required,
        \Closure $handler,
        string $permission = Permissions::READ,
        array $opts = [],
    ): void {
        $r->add(new ToolDefinition(
            $name,
            $title,
            $description,
            $category,
            Schema::object($props, $required),
            array_key_exists('output', $opts) ? $opts['output'] : Schema::out([]),
            $permission,
            $handler,
            $opts['destructive'] ?? false,
            $opts['idempotent'] ?? false,
            $opts['legacy'] ?? false,
        ));
    }

    /** @return array<string, array<string, mixed>> */
    protected function paging(int $max): array
    {
        return ['limit' => Schema::limit($max), 'cursor' => Schema::cursor()];
    }
}
