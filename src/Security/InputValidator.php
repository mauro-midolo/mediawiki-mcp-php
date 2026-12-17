<?php

declare(strict_types=1);

namespace MediaWikiMcp\Security;

/**
 * Strict validator for the JSON Schema subset used by tool input and output
 * schemas: type, properties, required, additionalProperties, items, minItems,
 * maxItems, uniqueItems, minLength, maxLength, pattern, minimum, maximum, enum,
 * const, oneOf (types only) and contentMediaType.
 *
 * Extra rules for strings, inherited from 1.0.0:
 *  - NUL bytes are always rejected;
 *  - strings must not be blank;
 *  - control characters are rejected, except tab/CR/LF in properties that
 *    declare a contentMediaType (wikitext and other multi-line text).
 */
final class InputValidator
{
    /**
     * @param array<string, mixed> $schema
     * @return string|null Error message, or null when valid.
     */
    public static function validate(array $schema, mixed $value, string $path = 'arguments', bool $strictStrings = true): ?string
    {
        if (isset($schema['oneOf']) && is_array($schema['oneOf'])) {
            foreach ($schema['oneOf'] as $option) {
                if (is_array($option) && self::validate($option, $value, $path, $strictStrings) === null) {
                    return null;
                }
            }
            return "Invalid argument: $path";
        }
        $types = (array)($schema['type'] ?? []);
        if ($types !== []) {
            $ok = false;
            foreach ($types as $t) {
                if (self::isType($value, (string)$t)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return "Invalid argument: $path";
            }
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            return "Invalid argument: $path";
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return "Invalid argument: $path";
        }
        if (is_string($value)) {
            return self::string($schema, $value, $path, $strictStrings);
        }
        if (is_int($value) || is_float($value)) {
            if ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum'])) {
                return "Invalid argument: $path";
            }
            return null;
        }
        if (is_array($value) && array_is_list($value) && !($value === [] && in_array('object', $types, true))) {
            $n = count($value);
            if ((isset($schema['minItems']) && $n < $schema['minItems']) || (isset($schema['maxItems']) && $n > $schema['maxItems'])) {
                return "Invalid argument: $path";
            }
            if (($schema['uniqueItems'] ?? false) === true && count(array_unique(array_map('serialize', $value))) !== $n) {
                return "Invalid argument: $path";
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $i => $item) {
                    $err = self::validate($schema['items'], $item, $path . '[' . $i . ']', $strictStrings);
                    if ($err !== null) {
                        return $err;
                    }
                }
            }
            return null;
        }
        if ($value instanceof \stdClass || (is_array($value) && in_array('object', $types, true))) {
            $props = is_object($value) ? get_object_vars($value) : $value;
            $defs = (array)($schema['properties'] ?? []);
            foreach ((array)($schema['required'] ?? []) as $req) {
                if (!array_key_exists($req, $props)) {
                    return $path === 'arguments' ? 'Invalid arguments: missing ' . $req : "Invalid argument: $path.$req";
                }
            }
            foreach ($props as $k => $v) {
                $k = (string)$k;
                if (!isset($defs[$k])) {
                    if (($schema['additionalProperties'] ?? true) === false) {
                        return $path === 'arguments' ? 'Invalid arguments: unexpected ' . substr($k, 0, 64) : "Invalid argument: $path";
                    }
                    continue;
                }
                $name = $path === 'arguments' ? $k : "$path.$k";
                $err = self::validate((array)$defs[$k], $v, $name, $strictStrings);
                if ($err !== null) {
                    return $err;
                }
            }
        }
        return null;
    }

    /** @param array<string, mixed> $schema */
    private static function string(array $schema, string $v, string $path, bool $strict): ?string
    {
        if (!mb_check_encoding($v, 'UTF-8') || str_contains($v, "\0")) {
            return "Invalid argument: $path";
        }
        if ($strict) {
            if (trim($v) === '' && ($schema['minLength'] ?? 1) > 0) {
                return "Invalid argument: $path";
            }
            $multiline = isset($schema['contentMediaType']);
            $pattern = $multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/';
            if (preg_match($pattern, $v)) {
                return "Invalid argument: $path";
            }
        }
        $len = mb_strlen($v, 'UTF-8');
        if ((isset($schema['minLength']) && $len < $schema['minLength']) || (isset($schema['maxLength']) && $len > $schema['maxLength'])) {
            return "Invalid argument: $path";
        }
        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $re = '/' . str_replace('/', '\/', $schema['pattern']) . '/u';
            if (@preg_match($re, $v) !== 1) {
                return "Invalid argument: $path";
            }
        }
        return null;
    }

    private static function isType(mixed $v, string $type): bool
    {
        return match ($type) {
            'string' => is_string($v),
            'integer' => is_int($v),
            'number' => is_int($v) || is_float($v),
            'boolean' => is_bool($v),
            'null' => $v === null,
            'array' => is_array($v) && array_is_list($v),
            'object' => $v instanceof \stdClass || (is_array($v) && ($v === [] || !array_is_list($v))),
            default => false,
        };
    }
}
