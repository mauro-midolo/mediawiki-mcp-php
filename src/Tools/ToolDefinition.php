<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools;

use MediaWikiMcp\Auth\Permissions;

/** One MCP tool: metadata, schemas, required permission and handler. */
final class ToolDefinition
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed>|null $outputSchema
     * @param \Closure(array<string, mixed>, ToolContext): array<string, mixed> $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly string $category,
        public readonly array $inputSchema,
        public readonly ?array $outputSchema,
        public readonly string $permission,
        public readonly \Closure $handler,
        public readonly bool $destructive = false,
        public readonly bool $idempotent = false,
        public readonly bool $legacy = false,
    ) {
    }

    public function isReadOnly(): bool
    {
        return $this->permission === Permissions::READ;
    }

    /** MCP Tool object for the negotiated protocol version. */
    public function toArray(string $protocolVersion): array
    {
        $modern = $protocolVersion >= '2025-06-18';
        $tool = ['name' => $this->name];
        if ($modern) {
            $tool['title'] = $this->title;
        }
        $tool['description'] = $this->description;
        $tool['inputSchema'] = $this->inputSchema;
        if ($modern && $this->outputSchema !== null) {
            $tool['outputSchema'] = $this->outputSchema;
        }
        $tool['annotations'] = [
            'title' => $this->title,
            'readOnlyHint' => $this->isReadOnly(),
            'destructiveHint' => $this->destructive,
            'idempotentHint' => $this->isReadOnly() || $this->idempotent,
            'openWorldHint' => true,
        ];
        return $tool;
    }
}
