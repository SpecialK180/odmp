<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Checks of section 9, rule 7 for the levels `visits` and `throws`:
 * arithmetic and agreement of the parts. The rules of the match are the sender's
 * responsibility (section 3) and are not checked here.
 */
final class LegChecker
{
    private array $m;
    private array $g;
    private int $n;
    private array $ids;
    private \Closure $issue;

    public function __construct(array $m, array $g, int $n, array $identities, \Closure $issue)
    {
        $this->m = $m;
        $this->g = $g;
        $this->n = $n;
        $this->ids = $identities;
        $this->issue = $issue;
    }

    private function issue(string $code, string $member, string $message): void
    {
        ($this->issue)($code, $member, $message);
    }

    public function check(): void
    {
        $legs = $this->m['legs'];
        if (!array_is_list($legs)) {
            $this->issue('invalid_message', 'legs', 'legs is an array');
            return;
        }
        foreach ($legs as $i => $leg) {
            if (!$this->legShape($leg, "legs[$i]")) {
                return;
            }
        }
        $count = count($legs);
        foreach ($legs as $i => $leg) {
            $this->legState($leg, "legs[$i]", $i === $count - 1);
            $this->visits($leg, "legs[$i]", $i === $count - 1);
        }
        $this->numbering($legs);
        $this->recount($legs);
    }

    private function legShape(mixed $leg, string $at): bool
    {
        $side = fn($v) => is_int($v) && $v >= 1 && $v <= $this->n;
        $ok = is_array($leg) && is_int($leg['leg'] ?? null) && $leg['leg'] >= 1
            && array_key_exists('set', $leg) && ($leg['set'] === null || (is_int($leg['set']) && $leg['set'] >= 1))
            && $side($leg['starter_side'] ?? null)
            && array_key_exists('winner_side', $leg) && ($leg['winner_side'] === null || $side($leg['winner_side']))
            && array_key_exists('ended_by', $leg) && in_array($leg['ended_by'], ['checkout', 'round_limit', 'abandoned', null], true)
            && is_array($leg['visits'] ?? null) && array_is_list($leg['visits']);
        if (!$ok) {
            $this->issue('invalid_message', $at, 'leg members missing or of the wrong type');
        }
        return $ok;
    }

    private function legState(array $leg, string $at, bool $isLast): void
    {
        $outcome = $this->m['result']['outcome'];
        $end = $leg['ended_by'];
        if ($end === null && (!$isLast || $outcome !== 'in_progress')) {
            $this->issue('inconsistent_result', "$at.ended_by", 'only the last leg of a match in progress is open');
        }
        if ($end === 'abandoned' && (!$isLast || $outcome === 'in_progress')) {
            $this->issue('inconsistent_result', "$at.ended_by", 'only the last leg of a finished match is abandoned');
        }
        if (in_array($end, [null, 'abandoned'], true) && $leg['winner_side'] !== null) {
            $this->issue('inconsistent_result', "$at.winner_side", 'an open or abandoned leg has no winner');
        }
        if ($end === 'checkout' && $leg['winner_side'] === null) {
            $this->issue('inconsistent_result', "$at.winner_side", 'a leg ended by checkout has a winner');
        }

    }

    // ------------------------------------------------------------------ visits

    private function visits(array $leg, string $at, bool $lastLeg): void
    {
        $remaining = [];
        foreach ($this->m['sides'] as $i => $s) {
            $remaining[$i + 1] = $s['start_score'] ?? $this->g['start_score'];
        }
        $reachedZero = false;
        $last = count($leg['visits']) - 1;
        foreach ($leg['visits'] as $k => $v) {
            $vat = "$at.visits[$k]";
            if (!$this->visitShape($v, $vat)) {
                return;
            }
            if ($reachedZero) {
                $this->issue('inconsistent_result', $vat, 'visit after a visit that reached 0');
            }
            $this->player($v, $vat);
            $this->arithmetic($v, $remaining[$v['side']], $vat);
            $this->openVisit($v, $vat, $lastLeg && $k === $last && $leg['ended_by'] === null);
            if (isset($v['darts'])) {
                $this->darts($v, $vat);
            } elseif ($this->m['detail_level'] === 'throws') {
                $this->issue('invalid_message', "$vat.darts", 'darts are required at detail level throws');
            }
            $remaining[$v['side']] = $v['remaining'];
            $reachedZero = $reachedZero || $v['remaining'] === 0;
        }
        $this->legEnd($leg, $at, $reachedZero);
    }

    private function visitShape(mixed $v, string $at): bool
    {
        $ok = is_array($v) && is_int($v['side'] ?? null) && $v['side'] >= 1 && $v['side'] <= $this->n
            && is_int($v['score'] ?? null) && $v['score'] >= 0 && $v['score'] <= 180
            && is_int($v['remaining'] ?? null) && $v['remaining'] >= 0
            && is_bool($v['bust'] ?? null) && is_int($v['darts_thrown'] ?? null)
            && $v['darts_thrown'] >= 1 && $v['darts_thrown'] <= 3
            && (!isset($v['open']) || is_bool($v['open']))
            && (!isset($v['darts']) || (is_array($v['darts']) && array_is_list($v['darts'])));
        if (!$ok) {
            $this->issue('invalid_message', $at, 'visit members missing, of the wrong type or out of range');
        }
        return $ok;
    }

    private function player(array $v, string $at): void
    {
        if (!isset($v['player'])) {
            return;
        }
        $side = is_array($v['player']) ? ($this->ids[Validator::identity($v['player'])] ?? null) : null;
        if ($side !== $v['side']) {
            $this->issue('inconsistent_result', "$at.player", 'player is not a member of the side');
        }
    }

    private function arithmetic(array $v, int $before, string $at): void
    {
        if ($v['remaining'] !== $before - $v['score']) {
            $this->issue('inconsistent_result', "$at.remaining", "remaining {$v['remaining']} does not follow from $before - {$v['score']}");
        }
        if ($v['bust'] && $v['score'] !== 0) {
            $this->issue('inconsistent_result', "$at.score", 'a bust scores 0');
        }
        if (empty($v['open']) && ($v['bust'] || $v['remaining'] !== 0) && $v['darts_thrown'] !== 3) {
            $this->issue('inconsistent_result', "$at.darts_thrown", 'a visit that does not reach 0 counts 3 darts');
        }
    }

    private function openVisit(array $v, string $at, bool $allowed): void
    {
        if (empty($v['open'])) {
            return;
        }
        if (!$allowed || $this->m['result']['outcome'] !== 'in_progress') {
            $this->issue('inconsistent_result', "$at.open", 'only the last visit of the open leg of a match in progress is open');
        }
        if ($v['bust'] || $v['remaining'] === 0 || !isset($v['darts'])) {
            $this->issue('inconsistent_result', "$at.open", 'an open visit has darts, no bust and a remaining score above 0');
        }
    }

    private function darts(array $v, string $at): void
    {
        foreach ($v['darts'] as $j => $d) {
            if (!$this->dartShape($d, "$at.darts[$j]")) {
                return;
            }
        }
        $count = count($v['darts']);
        $ok = $v['bust'] && empty($v['open']) ? $count >= 1 && $count <= 3 : $count === $v['darts_thrown'];
        if (!$ok) {
            $this->issue('inconsistent_result', "$at.darts", 'number of darts does not match darts_thrown');
        }
        $sum = array_sum(array_column($v['darts'], 'score'));
        if (!$v['bust'] && $sum !== $v['score']) {
            $this->issue('inconsistent_result', "$at.darts", "dart scores add up to $sum, visit score is {$v['score']}");
        }
    }

    private function dartShape(mixed $d, string $at): bool
    {
        $ok = is_array($d) && is_int($d['score'] ?? null) && $d['score'] >= 0 && $d['score'] <= 60
            && (!isset($d['sector']) || Rules::isSector($d['sector']))
            && (!isset($d['coordinates']) || (is_array($d['coordinates']) && count($d['coordinates']) === 2
                && is_numeric($d['coordinates'][0] ?? null) && is_numeric($d['coordinates'][1] ?? null)));
        if (!$ok) {
            $this->issue('invalid_message', $at, 'a dart has a score 0-60, optionally a known sector and coordinates [x, y]');
        }
        return $ok;
    }

    private function legEnd(array $leg, string $at, bool $reachedZero): void
    {
        $last = end($leg['visits']) ?: null;
        switch ($leg['ended_by']) {
            case 'checkout':
                if ($last === null || $last['remaining'] !== 0 || $last['side'] !== $leg['winner_side']) {
                    $this->issue('inconsistent_result', "$at.ended_by", 'the last visit of a checkout leg reaches 0 for the winner');
                }
                break;
            case 'round_limit':
                if ($reachedZero) {
                    $this->issue('inconsistent_result', "$at.ended_by", 'a leg ended by round_limit has no finish');
                }
                break;
            default:
                if ($reachedZero) {
                    $this->issue('inconsistent_result', "$at.ended_by", 'a visit reached 0, but the leg is not ended by checkout');
                }
        }
    }

    // ---------------------------------------------------------- legs and sets

    private function numbering(array $legs): void
    {
        $sets = $this->g['sets_to_win'] !== null;
        $set = 1;
        $legNo = 0;
        foreach ($legs as $i => $leg) {
            if (!$sets) {
                $ok = $leg['set'] === null && $leg['leg'] === $i + 1;
            } elseif ($leg['set'] === $set && $leg['leg'] === $legNo + 1) {
                $ok = true;
            } else {
                $ok = $leg['set'] === $set + 1 && $leg['leg'] === 1;
                $set = $leg['set'] ?? $set;
                $legNo = 0;
            }
            $legNo++;
            if (!$ok) {
                $this->issue('inconsistent_result', "legs[$i].leg", 'legs and sets are numbered 1, 2, ... in order');
            }
        }
    }

    private function recount(array $legs): void
    {
        $r = $this->m['result'];
        $totals = array_fill(0, $this->n, 0);
        $rows = [];
        foreach ($legs as $leg) {
            $set = ($leg['set'] ?? 1) - 1;
            $rows[$set] ??= array_fill(0, $this->n, 0);
            if (($w = $leg['winner_side']) !== null) {
                $totals[$w - 1]++;
                $rows[$set][$w - 1]++;
            }
        }
        if ($totals !== $r['legs']) {
            $this->issue('inconsistent_result', 'result.legs', 'result.legs does not equal the leg winners');
        }
        if ($this->g['sets_to_win'] !== null && array_values($rows) !== $r['set_scores']) {
            $this->issue('inconsistent_result', 'result.set_scores', 'set_scores does not equal the leg winners per set');
        }
    }
}