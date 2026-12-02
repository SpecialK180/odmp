<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Statistics a receiver derives from visits (section 8).
 * Values are keyed per player (visits with `player`) and per side (all visits).
 */
final class Stats
{
    public static function compute(array $match): array
    {
        $g = $match['game'];
        $acc = ['players' => [], 'sides' => []];
        $starts = [];
        foreach ($match['sides'] as $s) {
            $starts[$s['side']] = $s['start_score'] ?? $g['start_score'];
        }
        foreach ($match['legs'] ?? [] as $leg) {
            self::leg($leg, $g, $starts, $acc);
        }
        foreach (['players', 'sides'] as $k) {
            foreach ($acc[$k] as $key => $a) {
                $acc[$k][$key] = self::finish($a);
            }
        }
        return $acc;
    }

    private static function leg(array $leg, array $g, array $starts, array &$acc): void
    {
        $rem = $starts;
        $visitNo = [];
        $legDarts = [];
        foreach ($leg['visits'] as $v) {
            if (!empty($v['open'])) {
                continue;
            }
            $keys = ['sides' => (string)$v['side']];
            if (isset($v['player'])) {
                $keys['players'] = Validator::identity($v['player']);
            }
            [$attempts, $hits, $known] = self::checkoutDarts($v, $rem[$v['side']], $g['out']);
            foreach ($keys as $k => $key) {
                $a = &$acc[$k][$key];
                $a ??= self::empty();
                $visitNo[$k][$key] = ($visitNo[$k][$key] ?? 0) + 1;
                $legDarts[$k][$key] = ($legDarts[$k][$key] ?? 0) + $v['darts_thrown'];
                $a['points'] += $v['score'];
                $a['darts'] += $v['darts_thrown'];
                if ($visitNo[$k][$key] <= 3) {
                    $a['first9_points'] += $v['score'];
                    $a['first9_darts'] += $v['darts_thrown'];
                }
                $a['highest_visit'] = max($a['highest_visit'], $v['score']);
                $a['visits_180'] += $v['score'] === 180 ? 1 : 0;
                if ($v['score'] >= 100) {
                    $a['high_visits'][] = $v['score'];
                }
                if ($v['remaining'] === 0 && !$v['bust']) {
                    $a['checkouts'][] = $v['score'];
                    $a['won_leg_darts'][] = $legDarts[$k][$key];
                }
                $a['attempts_known'] = $a['attempts_known'] && $known;
                $a['checkout_attempts'] += $attempts;
                $a['checkout_hits'] += $hits;
                unset($a);
            }
            $rem[$v['side']] = $v['remaining'];
        }
    }

    /**
     * Checkout attempts from dart scores (section 8): a dart is an attempt when the
     * remaining score before it is a value one dart satisfying `out` can score.
     * @return array{0: int, 1: int, 2: bool} attempts, hits, whether the visit carries darts
     */
    private static function checkoutDarts(array $v, int $start, string $out): array
    {
        $darts = $v['darts'] ?? [];
        if (!$darts) {
            return [0, 0, false];
        }
        $finishable = Rules::ruleScores($out);
        $rem = $start;
        $attempts = 0;
        foreach ($darts as $d) {
            $attempts += isset($finishable[$rem]) ? 1 : 0;
            $rem -= $d['score'];
        }
        return [$attempts, !$v['bust'] && $v['remaining'] === 0 ? 1 : 0, true];
    }

    private static function empty(): array
    {
        return ['points' => 0, 'darts' => 0, 'first9_points' => 0, 'first9_darts' => 0, 'highest_visit' => 0,
            'visits_180' => 0, 'high_visits' => [], 'checkouts' => [], 'won_leg_darts' => [],
            'checkout_attempts' => 0, 'checkout_hits' => 0, 'attempts_known' => true];
    }

    private static function finish(array $a): array
    {
        $avg = fn($p, $d) => $d > 0 ? round($p / $d * 3, 2) : null;
        $a['average'] = $avg($a['points'], $a['darts']);
        $a['first9_average'] = $avg($a['first9_points'], $a['first9_darts']);
        $a['highest_finish'] = $a['checkouts'] ? max($a['checkouts']) : null;
        $a['best_leg'] = $a['won_leg_darts'] ? min($a['won_leg_darts']) : null;
        if (!$a['attempts_known']) {
            $a['checkout_attempts'] = $a['checkout_hits'] = null;
        }
        $a['checkout_rate'] = $a['checkout_attempts'] ? round($a['checkout_hits'] / $a['checkout_attempts'], 4) : null;
        unset($a['attempts_known']);
        return $a;
    }

    /**
     * Highlights a receiver may show: high scores, high finishes, short legs.
     * Thresholds are the receiver's configuration.
     */
    public static function highlights(array $stats, int $highScoreMin = 162, int $highFinishMin = 100, int $lowDartMax = 21): array
    {
        return [
            'high_scores' => array_values(array_filter($stats['high_visits'], fn($s) => $s >= $highScoreMin)),
            'high_finishes' => array_values(array_filter($stats['checkouts'], fn($s) => $s >= $highFinishMin && $s <= 170)),
            'low_dart_legs' => array_values(array_filter($stats['won_leg_darts'], fn($d) => $d <= $lowDartMax)),
        ];
    }
}
