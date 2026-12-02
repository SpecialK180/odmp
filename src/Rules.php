<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Scoring rules of ODMP section 7.2: dart values, doubles, entry and finish rules,
 * and which scores are reachable at all.
 */
final class Rules
{
    public const SECTOR_PATTERN = '/^(?:[SDT](?:[1-9]|1\d|20)|25|Bull|None)$/';
    public const IN_OUT = ['straight', 'double', 'master'];
    public const BULL = ['25_50', '50_50'];

    public static function isSector(mixed $s): bool
    {
        return is_string($s) && preg_match(self::SECTOR_PATTERN, $s) === 1;
    }

    public static function sectorValue(string $sector, string $bull): int
    {
        if ($sector === 'None') {
            return 0;
        }
        if ($sector === 'Bull') {
            return 50;
        }
        if ($sector === '25') {
            return $bull === '50_50' ? 50 : 25;
        }
        $n = (int)substr($sector, 1);
        return match ($sector[0]) {
            'D' => 2 * $n,
            'T' => 3 * $n,
            default => $n,
        };
    }

    public static function isDouble(string $sector, string $bull): bool
    {
        return $sector[0] === 'D' || $sector === 'Bull' || ($sector === '25' && $bull === '50_50');
    }

    public static function isTreble(string $sector): bool
    {
        return $sector[0] === 'T';
    }

    /** Does a dart in this sector satisfy an entry or finish rule? */
    public static function satisfies(string $rule, string $sector, string $bull): bool
    {
        return match ($rule) {
            'straight' => $sector !== 'None',
            'double' => self::isDouble($sector, $bull),
            'master' => self::isDouble($sector, $bull) || self::isTreble($sector),
        };
    }

    /** All points a single dart can score (0 included). */
    public static function dartScores(): array
    {
        static $set = null;
        if ($set === null) {
            $set = [0 => true, 25 => true, 50 => true];
            for ($n = 1; $n <= 20; $n++) {
                $set[$n] = $set[2 * $n] = $set[3 * $n] = true;
            }
        }
        return $set;
    }

    /** Points a dart can score while satisfying a rule (for score-only plausibility). */
    public static function ruleScores(string $rule): array
    {
        $set = [];
        if ($rule === 'straight') {
            $set = self::dartScores();
            unset($set[0]);
            return $set;
        }
        for ($n = 1; $n <= 20; $n++) {
            $set[2 * $n] = true;
            if ($rule === 'master') {
                $set[3 * $n] = true;
            }
        }
        $set[50] = true;
        return $set;
    }

    /** Sums reachable with exactly $darts darts, each from dartScores(). */
    public static function visitScores(int $darts): array
    {
        static $cache = [];
        if (!isset($cache[$darts])) {
            $sums = [0 => true];
            for ($i = 0; $i < $darts; $i++) {
                $sums = self::addDart($sums, self::dartScores());
            }
            $cache[$darts] = $sums;
        }
        return $cache[$darts];
    }

    /** Checkout values reachable with $darts darts, the last one satisfying $out. */
    public static function checkoutScores(int $darts, string $out): array
    {
        static $cache = [];
        $key = $darts . $out;
        if (!isset($cache[$key])) {
            $cache[$key] = self::addDart(self::visitScores($darts - 1), self::ruleScores($out));
        }
        return $cache[$key];
    }

    /**
     * Plays the sectors of one visit under section 7.2, as a sender does.
     * A bust voids the whole visit, including an entry made in it.
     * `scores` holds the score of every dart thrown, also in a bust.
     */
    public static function playVisit(array $sectors, int $start, bool $entered, array $g): array
    {
        $rem = $start;
        $in = $entered;
        $scores = [];
        foreach ($sectors as $j => $sector) {
            $value = self::sectorValue($sector, $g['bull']);
            if (!$in && !self::satisfies($g['in'], $sector, $g['bull'])) {
                $scores[] = 0;
                continue;
            }
            $in = true;
            $scores[] = $value;
            $new = $rem - $value;
            if ($new < 0 || ($new === 1 && $g['out'] !== 'straight') || ($new === 0 && !self::satisfies($g['out'], $sector, $g['bull']))) {
                return ['score' => 0, 'remaining' => $start, 'bust' => true, 'thrown' => $j + 1, 'entered' => $entered, 'scores' => $scores];
            }
            $rem = $new;
            if ($rem === 0) {
                return ['score' => $start, 'remaining' => 0, 'bust' => false, 'thrown' => $j + 1, 'entered' => true, 'scores' => $scores];
            }
        }
        return ['score' => $start - $rem, 'remaining' => $rem, 'bust' => false, 'thrown' => count($sectors), 'entered' => $in, 'scores' => $scores];
    }

    private static function addDart(array $sums, array $dart): array
    {
        $next = [];
        foreach (array_keys($sums) as $s) {
            foreach (array_keys($dart) as $d) {
                $next[$s + $d] = true;
            }
        }
        return $next;
    }
}
