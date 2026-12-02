<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Decodes a message body as I-JSON (section 5): UTF-8 without byte order mark,
 * no duplicate member names, limited nesting depth.
 */
final class Json
{
    public const MAX_INT = 9007199254740991; // 2^53 - 1
    public const MAX_DEPTH = 32;

    /**
     * @return array{0: mixed, 1: ?string} the decoded value and an error, or null if the body is valid
     */
    public static function decode(string $body, int $maxDepth = self::MAX_DEPTH): array
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            return [null, 'byte order mark'];
        }
        if (!mb_check_encoding($body, 'UTF-8')) {
            return [null, 'not UTF-8'];
        }
        try {
            // PHP counts the depth of a scalar inside the innermost array as one more level
            $value = json_decode($body, true, $maxDepth + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [null, $e->getMessage()];
        }
        $dup = self::duplicateMember($body);
        if ($dup !== null) {
            return [null, "duplicate member name \"$dup\""];
        }
        return [$value, null];
    }

    /** Finds the first object with two members of the same name. The body must be valid JSON. */
    public static function duplicateMember(string $s): ?string
    {
        $stack = []; // per open container: [isObject, expectsKey, names]
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '"') {
                $start = $i;
                for ($i++; $s[$i] !== '"'; $i++) {
                    if ($s[$i] === '\\') {
                        $i++;
                    }
                }
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top][0] && $stack[$top][1]) {
                    $name = json_decode(substr($s, $start, $i - $start + 1));
                    if (isset($stack[$top][2][$name])) {
                        return $name;
                    }
                    $stack[$top][2][$name] = true;
                    $stack[$top][1] = false;
                }
            } elseif ($c === '{' || $c === '[') {
                $stack[] = [$c === '{', $c === '{', []];
            } elseif ($c === '}' || $c === ']') {
                array_pop($stack);
            } elseif ($c === ',' && $stack && $stack[count($stack) - 1][0]) {
                $stack[count($stack) - 1][1] = true;
            }
        }
        return null;
    }
}
