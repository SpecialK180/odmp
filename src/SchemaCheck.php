<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Minimal JSON Schema (draft 2020-12) checker for schema/odmp-1.schema.json, without dependencies.
 *
 * Supports the keywords the schema uses: $ref (local), type, const, enum, required, properties,
 * items, minItems, maxItems, minimum, maximum, minLength, maxLength, pattern, allOf, anyOf, oneOf,
 * if/then/else. Unlike JSON Schema, `integer` accepts only values PHP decoded as int, so `1.0` is
 * refused, as section 5 requires.
 */
final class SchemaCheck
{
    /** @return list<string> errors, empty if the value matches */
    public static function validate(mixed $value, array $schema): array
    {
        $errors = [];
        (new self($schema))->check($value, $schema, '$', $errors);
        return $errors;
    }

    private function __construct(private array $root)
    {
    }

    private function check(mixed $v, array $s, string $at, array &$errors): void
    {
        if (isset($s['$ref'])) {
            $this->check($v, $this->resolve($s['$ref']), $at, $errors);
        }
        if (isset($s['type']) && !$this->hasType($v, (array)$s['type'])) {
            $errors[] = "$at: expected " . implode('|', (array)$s['type']);
            return;
        }
        if (array_key_exists('const', $s) && $v !== $s['const']) {
            $errors[] = "$at: expected " . json_encode($s['const']);
        }
        if (isset($s['enum']) && !in_array($v, $s['enum'], true)) {
            $errors[] = "$at: not one of the listed values";
        }
        if (is_int($v) || is_float($v)) {
            if (isset($s['minimum']) && $v < $s['minimum']) {
                $errors[] = "$at: below {$s['minimum']}";
            }
            if (isset($s['maximum']) && $v > $s['maximum']) {
                $errors[] = "$at: above {$s['maximum']}";
            }
        }
        if (is_string($v)) {
            $len = mb_strlen($v, 'UTF-8');
            if (isset($s['minLength']) && $len < $s['minLength']) {
                $errors[] = "$at: shorter than {$s['minLength']}";
            }
            if (isset($s['maxLength']) && $len > $s['maxLength']) {
                $errors[] = "$at: longer than {$s['maxLength']}";
            }
            if (isset($s['pattern']) && !preg_match('/' . str_replace('/', '\/', $s['pattern']) . '/u', $v)) {
                $errors[] = "$at: does not match {$s['pattern']}";
            }
        }
        if (is_array($v) && array_is_list($v) && ($v !== [] || !$this->isObjectSchema($s))) {
            if (isset($s['minItems']) && count($v) < $s['minItems']) {
                $errors[] = "$at: fewer than {$s['minItems']} items";
            }
            if (isset($s['maxItems']) && count($v) > $s['maxItems']) {
                $errors[] = "$at: more than {$s['maxItems']} items";
            }
            if (isset($s['items'])) {
                foreach ($v as $i => $item) {
                    $this->check($item, $s['items'], "{$at}[$i]", $errors);
                }
            }
        } elseif (is_array($v)) {
            foreach ($s['required'] ?? [] as $k) {
                if (!array_key_exists($k, $v)) {
                    $errors[] = "$at: missing $k";
                }
            }
            foreach ($s['properties'] ?? [] as $k => $sub) {
                if (array_key_exists($k, $v)) {
                    $this->check($v[$k], $sub, "$at.$k", $errors);
                }
            }
        }
        foreach ($s['allOf'] ?? [] as $sub) {
            $this->check($v, $sub, $at, $errors);
        }
        if (isset($s['anyOf']) && !array_filter($s['anyOf'], fn($sub) => $this->matches($v, $sub))) {
            $errors[] = "$at: matches none of anyOf";
        }
        if (isset($s['oneOf']) && count(array_filter($s['oneOf'], fn($sub) => $this->matches($v, $sub))) !== 1) {
            $errors[] = "$at: does not match exactly one of oneOf";
        }
        if (isset($s['if'])) {
            $branch = $this->matches($v, $s['if']) ? ($s['then'] ?? null) : ($s['else'] ?? null);
            if ($branch !== null) {
                $this->check($v, $branch, $at, $errors);
            }
        }
    }

    private function matches(mixed $v, array $s): bool
    {
        $errors = [];
        $this->check($v, $s, '', $errors);
        return !$errors;
    }

    private function resolve(string $ref): array
    {
        if (!str_starts_with($ref, '#/')) {
            throw new \InvalidArgumentException("only local references: $ref");
        }
        $node = $this->root;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $node = $node[$part];
        }
        return $node;
    }

    /** PHP decodes {} and [] both to an empty array; an empty array matches either. */
    private function hasType(mixed $v, array $types): bool
    {
        foreach ($types as $t) {
            $ok = match ($t) {
                'object' => is_array($v) && ($v === [] || !array_is_list($v)),
                'array' => is_array($v) && array_is_list($v),
                'string' => is_string($v),
                'integer' => is_int($v),
                'number' => is_int($v) || is_float($v),
                'boolean' => is_bool($v),
                'null' => $v === null,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private function isObjectSchema(array $s): bool
    {
        return in_array('object', (array)($s['type'] ?? []), true) || isset($s['required']) || isset($s['properties']);
    }
}
