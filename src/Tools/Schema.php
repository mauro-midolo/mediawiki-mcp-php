<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools;

/** JSON Schema builders shared by tool definitions. */
final class Schema
{
    /** Characters MediaWiki never allows in titles; "|" and "#" also break multi-value parameters. */
    public const TITLE_PATTERN = '^[^#<>\[\]|{}]+$';

    public static function title(int $max = 255, string $description = ''): array
    {
        return self::describe(['type' => 'string', 'minLength' => 1, 'maxLength' => $max, 'pattern' => self::TITLE_PATTERN], $description);
    }

    public static function string(int $max, string $description = '', int $min = 1): array
    {
        return self::describe(['type' => 'string', 'minLength' => $min, 'maxLength' => $max], $description);
    }

    public static function text(int $max, string $description = '', int $min = 1): array
    {
        return self::describe(['type' => 'string', 'minLength' => $min, 'maxLength' => $max, 'contentMediaType' => 'text/x-wiki'], $description);
    }

    public static function reason(): array
    {
        return ['type' => 'string', 'minLength' => 1, 'maxLength' => 180, 'description' => 'Edit summary, prefixed with [Wiki MCP].'];
    }

    public static function int(int $min = 1, ?int $max = null, string $description = ''): array
    {
        $s = ['type' => 'integer', 'minimum' => $min];
        if ($max !== null) {
            $s['maximum'] = $max;
        }
        return self::describe($s, $description);
    }

    public static function revision(string $description = 'Current revision ID, as returned by fetch or get-page-info.'): array
    {
        return self::int(1, null, $description);
    }

    public static function namespace(string $description = 'Namespace number (0 = main).'): array
    {
        return self::int(0, 2147483647, $description);
    }

    public static function limit(int $max, int $default = 20): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'default' => min($default, $max)];
    }

    public static function cursor(): array
    {
        return ['type' => 'string', 'minLength' => 1, 'maxLength' => 8192, 'description' => 'nextCursor from the previous call with the same filters.'];
    }

    public static function part(): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'description' => 'Chunk number, up to parts.'];
    }

    /** @param list<string|int> $values */
    public static function enum(array $values, string $description = ''): array
    {
        $type = is_int($values[0] ?? null) ? 'integer' : 'string';
        $s = ['type' => $type, 'enum' => $values];
        if ($type === 'string') {
            $lengths = array_map('strlen', $values);
            $s['minLength'] = min($lengths);
            $s['maxLength'] = max($lengths);
        }
        return self::describe($s, $description);
    }

    public static function bool(string $description = ''): array
    {
        return self::describe(['type' => 'boolean'], $description);
    }

    public static function ticket(): array
    {
        return ['type' => 'string', 'minLength' => 75, 'maxLength' => 75, 'pattern' => '^[0-9]{10}\.[0-9a-f]{64}$'];
    }

    public static function confirmed(): array
    {
        return ['type' => 'boolean', 'const' => true, 'description' => 'Set to true only after the user explicitly approved this exact change.'];
    }

    public static function timestamp(string $description): array
    {
        return self::describe([
            'type' => 'string', 'minLength' => 10, 'maxLength' => 25,
            'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}(T[0-9]{2}:[0-9]{2}(:[0-9]{2})?(Z|[+-][0-9]{2}:[0-9]{2})?)?$',
        ], $description);
    }

    public static function arrayOf(array $items, int $min, int $max, bool $unique = true): array
    {
        $s = ['type' => 'array', 'items' => $items, 'minItems' => $min, 'maxItems' => $max];
        if ($unique) {
            $s['uniqueItems'] = true;
        }
        return $s;
    }

    /**
     * @param array<string, array<string, mixed>> $props
     * @param list<string> $required
     */
    public static function object(array $props, array $required = []): array
    {
        return ['type' => 'object', 'properties' => (object)$props, 'required' => $required, 'additionalProperties' => false];
    }

    /** Loose output schema: documents top-level fields without forbidding extra ones. */
    public static function out(array $props): array
    {
        return ['type' => 'object', 'properties' => (object)$props];
    }

    /** Output schema of cursor-paginated lists. */
    public static function listOut(array $extra = []): array
    {
        return self::out($extra + [
            'items' => ['type' => 'array'],
            'nextCursor' => ['type' => ['string', 'null']],
        ]);
    }

    private static function describe(array $schema, string $description): array
    {
        if ($description !== '') {
            $schema['description'] = $description;
        }
        return $schema;
    }
}
