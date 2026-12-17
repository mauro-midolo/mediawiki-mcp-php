<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools;

use MediaWikiMcp\Auth\Principal;
use MediaWikiMcp\Config\Config;

/** Holds every tool and decides which ones a principal can see and call. */
final class ToolRegistry
{
    /** @var array<string, ToolDefinition> */
    private array $tools = [];

    public function __construct(private readonly Config $config)
    {
    }

    public static function create(Config $config): self
    {
        $r = new self($config);
        $limit = $config->int('limits.max_list_limit', 50);
        foreach (
            [
            new Catalog\PageTools($config, $limit),
            new Catalog\SearchTools($limit),
            new Catalog\CategoryTools($limit),
            new Catalog\HistoryTools($limit),
            new Catalog\FileTools($config, $limit),
            new Catalog\MaintenanceTools($limit),
            new Catalog\TemplateTools($limit),
            new Catalog\BatchTools($config),
            new Catalog\AdminTools(),
            ] as $group
        ) {
            $group->register($r);
        }
        return $r;
    }

    public function add(ToolDefinition $tool): void
    {
        if (isset($this->tools[$tool->name])) {
            throw new \LogicException('Duplicate tool ' . $tool->name);
        }
        $this->tools[$tool->name] = $tool;
    }

    /** @return array<string, ToolDefinition> */
    public function all(): array
    {
        return $this->tools;
    }

    public function get(string $name): ?ToolDefinition
    {
        return $this->tools[$name] ?? null;
    }

    /** Enabled in configuration (tools.enabled allowlist and tools.disabled denylist). */
    public function isEnabled(string $name): bool
    {
        $enabled = $this->config->get('tools.enabled');
        if (is_array($enabled) && !in_array($name, $enabled, true)) {
            return false;
        }
        return !in_array($name, $this->config->array('tools.disabled'), true);
    }

    public function isVisible(ToolDefinition $tool, Principal $p): bool
    {
        return $this->isEnabled($tool->name) && $p->allowsTool($tool->name) && $p->can($tool->permission);
    }

    /** @return list<ToolDefinition> */
    public function visible(Principal $p): array
    {
        return array_values(array_filter($this->tools, fn (ToolDefinition $t) => $this->isVisible($t, $p)));
    }
}
