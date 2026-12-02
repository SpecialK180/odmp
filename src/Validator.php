<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Checks a message against ODMP 1.0.
 *
 * Checks format, arithmetic and match state (sections 5-9). The rules of the
 * match are the sender's responsibility (section 3) and are not checked.
 */
final class Validator
{
    public const MATCH_TYPES = ['match.updated', 'match.completed', 'match.corrected', 'match.deleted'];
    public const PLAYER_TYPES = ['player.create'];
    private const TS = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
    private const OUTCOMES = ['in_progress', 'won', 'drawn', 'abandoned'];

    private array $issues = [];
    private array $m = [];
    private array $g = [];
    private int $n = 0;
    private array $identities = [];

    /** @return list<array{code: string, member: string, message: string}> */
    public function validate(mixed $env): array
    {
        $this->issues = [];
        if ($this->envelope($env)) {
            $p = $env['payload'];
            if ($env['type'] === 'player.create') {
                $this->playerCreate($p);
            } elseif ($env['type'] === 'match.deleted') {
                $this->deletion($p);
            } elseif ($this->structure($p, $env['type'])) {
                $this->consistency($env['type']);
            }
        }
        return $this->issues;
    }

    /**
     * Steps 4 and 5 of section 9, rule 11: what the receiver needs before the revision check.
     * @return list<array{code: string, member: string, message: string}>
     */
    public function validateKey(mixed $env): array
    {
        $this->issues = [];
        if (!is_array($env) || !is_string($env['protocol'] ?? null)) {
            $this->issue('invalid_message', 'protocol', 'envelope without protocol');
        } elseif ($env['protocol'] !== 'odmp/1') {
            $this->issue('unsupported_version', 'protocol', "unsupported protocol {$env['protocol']}");
        } elseif (!in_array($env['type'] ?? null, [...self::MATCH_TYPES, ...self::PLAYER_TYPES], true)) {
            $this->issue('unsupported_capability', 'type', 'unknown message type');
        } elseif (!is_array($env['payload'] ?? null)) {
            $this->issue('invalid_message', 'payload', 'payload is an object');
        } else {
            if ($env['type'] === 'player.create') {
                $this->playerCreate($env['payload']);
            } else {
                $this->uuid($env['payload']['match_id'] ?? null);
                $this->positiveInt($env['payload']['revision'] ?? null, 'revision');
            }
        }
        return $this->issues;
    }

    private function issue(string $code, string $member, string $message): void
    {
        $this->issues[] = compact('code', 'member', 'message');
    }

    // ---------------------------------------------------------------- envelope

    private function envelope(mixed $e): bool
    {
        if (!is_array($e) || !is_string($e['protocol'] ?? null)) {
            $this->issue('invalid_message', 'protocol', 'envelope without protocol');
            return false;
        }
        if ($e['protocol'] !== 'odmp/1') {
            $this->issue('unsupported_version', 'protocol', "unsupported protocol {$e['protocol']}");
            return false;
        }
        if (!in_array($e['type'] ?? null, [...self::MATCH_TYPES, ...self::PLAYER_TYPES], true)) {
            $this->issue('unsupported_capability', 'type', 'unknown message type');
            return false;
        }
        $this->timestamp($e['sent_at'] ?? null, 'sent_at', true);
        $s = $e['source'] ?? null;
        if (!is_array($s) || !$this->text($s['client'] ?? null, 1, 200) || !$this->text($s['version'] ?? null, 1, 200)) {
            $this->issue('invalid_message', 'source', 'source.client and source.version are required');
        }
        if (isset($s['device']) && !$this->text($s['device'], 1, 40)) {
            $this->issue('invalid_message', 'source.device', 'device is 1-40 characters');
        }
        if (!is_array($e['payload'] ?? null)) {
            $this->issue('invalid_message', 'payload', 'payload is an object');
        }
        return !$this->issues;
    }

    /** Payload of `player.create` (section 12): `name` and `external_id`, both required. */
    private function playerCreate(array $p): void
    {
        if (!$this->text($p['name'] ?? null, 1, 80) || !preg_match('/\S/u', $p['name'])) {
            $this->issue('invalid_message', 'name', 'name is 1-80 characters');
        }
        if (!$this->text($p['external_id'] ?? null, 1, 80)) {
            $this->issue('invalid_message', 'external_id', 'external_id is required, 1-80 characters');
        }
    }

    private function deletion(array $p): void
    {
        $this->uuid($p['match_id'] ?? null);
        $this->positiveInt($p['revision'] ?? null, 'revision');
    }

    // --------------------------------------------------------------- structure

    private function structure(array $m, string $type): bool
    {
        $this->m = $m;
        $this->uuid($m['match_id'] ?? null);
        $this->positiveInt($m['revision'] ?? null, 'revision');
        $this->timestamp($m['played_at'] ?? null, 'played_at', true);
        $this->timestamp($m['ended_at'] ?? null, 'ended_at', false);
        if (array_key_exists('ranked', $m) && !is_bool($m['ranked'])) {
            $this->issue('invalid_message', 'ranked', 'ranked is a boolean');
        }
        foreach (['event' => 500, 'match_number' => 40, 'fixture_id' => 100] as $k => $max) {
            if (array_key_exists($k, $m) && !$this->text($m[$k], 1, $max)) {
                $this->issue('invalid_message', $k, "$k is a string");
            }
        }
        if (!in_array($m['detail_level'] ?? null, ['result', 'visits', 'throws'], true)) {
            $this->issue('unsupported_capability', 'detail_level', 'unknown detail level');
            return false;
        }
        if (!$this->game($m['game'] ?? null) || !$this->sides($m['sides'] ?? null)) {
            return false;
        }
        $this->resultShape($m['result'] ?? null);
        if ($m['detail_level'] !== 'result' && !is_array($m['legs'] ?? null)) {
            $this->issue('invalid_message', 'legs', 'legs are required at this detail level');
        }
        if (isset($m['checkout_stats']) && !is_array($m['checkout_stats'])) {
            $this->issue('invalid_message', 'checkout_stats', 'checkout_stats is an array');
        }
        return !$this->issues;
    }

    private function game(mixed $g): bool
    {
        if (!is_array($g)) {
            $this->issue('invalid_message', 'game', 'game is required');
            return false;
        }
        $enums = ['in' => Rules::IN_OUT, 'out' => Rules::IN_OUT, 'bull' => Rules::BULL,
            'format' => ['best_of', 'first_to']];
        foreach ($enums as $k => $values) {
            if (!array_key_exists($k, $g)) {
                $this->issue('invalid_message', "game.$k", "game.$k is required");
            } elseif (!in_array($g[$k], $values, true)) {
                $this->issue('unsupported_rules', "game.$k", "unknown value for game.$k");
            }
        }
        if (!is_int($g['start_score'] ?? null) || $g['start_score'] < 2 || $g['start_score'] > 9999) {
            $this->issue('unsupported_rules', 'game.start_score', 'start_score is 2-9999');
        }
        if (!is_int($g['legs_to_win'] ?? null) || $g['legs_to_win'] < 1) {
            $this->issue('invalid_message', 'game.legs_to_win', 'legs_to_win is an integer >= 1');
        }
        foreach (['max_legs', 'sets_to_win', 'max_rounds'] as $k) {
            if (!array_key_exists($k, $g) || ($g[$k] !== null && (!is_int($g[$k]) || $g[$k] < 1))) {
                $this->issue('invalid_message', "game.$k", "game.$k is null or an integer >= 1");
            }
        }

        $this->g = $g;
        return !$this->issues;
    }

    private function sides(mixed $sides): bool
    {
        if (!is_array($sides) || count($sides) < 2 || !array_is_list($sides)) {
            $this->issue('invalid_message', 'sides', 'two or more sides');
            return false;
        }
        $this->n = count($sides);
        $this->identities = [];
        foreach ($sides as $i => $side) {
            if (($side['side'] ?? null) !== $i + 1) {
                $this->issue('invalid_message', "sides[$i].side", 'sides are numbered 1, 2, ... in order');
            }
            if (isset($side['start_score']) && (!is_int($side['start_score']) || $side['start_score'] < 2 || $side['start_score'] > 9999)) {
                $this->issue('unsupported_rules', "sides[$i].start_score", 'start_score is 2-9999');
            }
            $players = $side['players'] ?? null;
            if (!is_array($players) || !$players) {
                $this->issue('invalid_message', "sides[$i].players", 'one or more players');
                continue;
            }
            foreach ($players as $j => $p) {
                $this->registerPlayer($p, $i + 1, "sides[$i].players[$j]");
            }
        }
        return !$this->issues;
    }

    private function registerPlayer(mixed $p, int $side, string $member): void
    {
        if (!is_array($p) || !$this->text($p['name'] ?? null, 1, 80) || !preg_match('/\S/u', $p['name'])) {
            $this->issue('invalid_message', $member, 'player name is 1-80 characters');
            return;
        }
        if (isset($p['external_id']) && !$this->text($p['external_id'], 1, 80)) {
            $this->issue('invalid_message', $member, 'external_id is 1-80 characters');
            return;
        }
        if (isset($p['id']) && !$this->text($p['id'], 1, 80)) {
            $this->issue('invalid_message', $member, 'id is 1-80 characters');
            return;
        }
        $key = self::identity($p);
        if (isset($this->identities[$key])) {
            $this->issue('invalid_message', $member, 'two players with the same identity');
        }
        $this->identities[$key] = $side;
    }

    public static function identity(array $p): string
    {
        if (isset($p['id'])) {
            return is_string($p['id']) ? 'i:' . $p['id'] : '?';
        }
        if (isset($p['external_id'])) {
            return is_string($p['external_id']) ? 'x:' . $p['external_id'] : '?';
        }
        return is_string($p['name'] ?? null) ? 'n:' . self::normalizeName($p['name']) : '?';
    }

    public static function normalizeName(string $name): string
    {
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        return mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
    }

    private function resultShape(mixed $r): void
    {
        if (!is_array($r) || !in_array($r['outcome'] ?? null, self::OUTCOMES, true)) {
            $this->issue('invalid_message', 'result.outcome', 'unknown or missing outcome');
            return;
        }
        $w = $r['winner_side'] ?? null;
        if (!array_key_exists('winner_side', $r) || ($w !== null && (!is_int($w) || $w < 1 || $w > $this->n))) {
            $this->issue('invalid_message', 'result.winner_side', 'winner_side names a side');
        }
        if (!$this->intList($r['legs'] ?? null, $this->n)) {
            $this->issue('invalid_message', 'result.legs', 'one leg count per side');
        }
        $setsUsed = ($this->g['sets_to_win'] ?? null) !== null;
        foreach (['sets', 'set_scores', 'set_winners'] as $k) {
            $v = $r[$k] ?? null;
            if ($setsUsed === ($v === null)) {
                $this->issue('invalid_message', "result.$k", "result.$k is set exactly when sets are used");
            }
        }
        if ($setsUsed && !$this->intList($r['sets'] ?? null, $this->n)) {
            $this->issue('invalid_message', 'result.sets', 'one set count per side');
        }
        if ($setsUsed && !is_array($r['set_scores'] ?? null)) {
            $this->issue('invalid_message', 'result.set_scores', 'set_scores is an array');
            return;
        }
        foreach ((array)($r['set_scores'] ?? []) as $i => $row) {
            if (!$this->intList($row, $this->n)) {
                $this->issue('invalid_message', "result.set_scores[$i]", 'one leg count per side');
            }
        }
        if ($setsUsed) {
            $w = $r['set_winners'] ?? null;
            $ok = is_array($w) && array_is_list($w);
            foreach ($ok ? $w : [] as $x) {
                $ok = $ok && ($x === null || (is_int($x) && $x >= 1 && $x <= $this->n));
            }
            if (!$ok) {
                $this->issue('invalid_message', 'result.set_winners', 'set_winners lists a side or null per set');
            }
        }
    }

    // ------------------------------------------------------------- consistency

    private function consistency(string $type): void
    {
        $r = $this->m['result'];
        $this->outcomeFitsType($type, $r['outcome']);
        $this->setsAgree($r);
        if ($this->m['detail_level'] !== 'result') {
            (new LegChecker($this->m, $this->g, $this->n, $this->identities, fn(...$a) => $this->issue(...$a)))->check();
        }
        if (isset($this->m['checkout_stats'])) {
            $this->checkoutStats($this->m['checkout_stats']);
            if ($this->m['detail_level'] !== 'result' && !$this->issues) {
                $this->checkoutHitsAgree($this->m['checkout_stats']);
            }
        }
    }

    private function outcomeFitsType(string $type, string $outcome): void
    {
        if (($type === 'match.updated') !== ($outcome === 'in_progress')) {
            $this->issue('inconsistent_result', 'result.outcome', "outcome $outcome does not fit $type");
        }
        if (($this->m['result']['winner_side'] ?? null) !== null && $outcome !== 'won') {
            $this->issue('inconsistent_result', 'result.winner_side', 'winner_side is set only when outcome is won');
        }
        if ($outcome === 'won' && ($this->m['result']['winner_side'] ?? null) === null) {
            $this->issue('inconsistent_result', 'result.winner_side', 'a won match names its winner');
        }
        if (isset($this->m['ended_at']) === ($outcome === 'in_progress')) {
            $this->issue('inconsistent_result', 'ended_at', 'ended_at is present exactly when the match is finished');
        }
        if (isset($this->m['ended_at']) && strtotime($this->m['ended_at']) < strtotime($this->m['played_at'])) {
            $this->issue('inconsistent_result', 'ended_at', 'ended_at before played_at');
        }
    }

    /** Set scores agree with the leg counts; the outcome itself is the sender's decision (section 3). */
    private function setsAgree(array $r): void
    {
        if ($this->g['sets_to_win'] === null) {
            return;
        }
        $rows = $r['set_scores'];
        $legs = array_fill(0, $this->n, 0);
        foreach ($rows as $row) {
            foreach ($row as $s => $l) {
                $legs[$s] += $l;
            }
        }
        if ($legs !== $r['legs']) {
            $this->issue('inconsistent_result', 'result.set_scores', 'set_scores do not add up to result.legs');
        }
        if (count($r['set_winners']) !== count($rows)) {
            $this->issue('inconsistent_result', 'result.set_winners', 'set_winners has one entry per entry of set_scores');
            return;
        }
        $won = array_fill(0, $this->n, 0);
        foreach ($r['set_winners'] as $w) {
            if ($w !== null) {
                $won[$w - 1]++;
            }
        }
        if ($won !== $r['sets']) {
            $this->issue('inconsistent_result', 'result.sets', 'result.sets does not equal the set winners');
        }
    }

    /** Where visits are present, checkout_hits equals the checkouts in them (section 9, rule 7). */
    private function checkoutHitsAgree(array $stats): void
    {
        $bySide = array_fill(1, $this->n, 0);
        $byPlayer = [];
        $attributed = array_fill(1, $this->n, true);
        foreach ($this->m['legs'] as $leg) {
            foreach ($leg['visits'] as $v) {
                $attributed[$v['side']] = $attributed[$v['side']] && isset($v['player']);
                if ($v['remaining'] === 0 && !$v['bust'] && empty($v['open'])) {
                    $bySide[$v['side']]++;
                    if (isset($v['player'])) {
                        $k = self::identity($v['player']);
                        $byPlayer[$k] = ($byPlayer[$k] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($stats as $i => $e) {
            if (isset($e['side']) && is_int($e['side']) && isset($bySide[$e['side']])) {
                $expected = $bySide[$e['side']];
            } elseif (isset($e['player']) && is_array($e['player']) && ($side = $this->identities[self::identity($e['player'])] ?? null) && $attributed[$side]) {
                $expected = $byPlayer[self::identity($e['player'])] ?? 0;
            } else {
                continue;
            }
            if ($e['checkout_hits'] !== $expected) {
                $this->issue('inconsistent_result', "checkout_stats[$i].checkout_hits", "checkout_hits {$e['checkout_hits']}, but $expected checkouts in the visits");
            }
        }
    }

    private function checkoutStats(array $stats): void
    {
        $seen = [];
        $sidesWithEntry = [];
        $playerSides = [];
        foreach ($stats as $i => $e) {
            $member = "checkout_stats[$i]";
            if (!is_array($e) || !is_int($e['checkout_attempts'] ?? null) || !is_int($e['checkout_hits'] ?? null)
                || $e['checkout_attempts'] < 0 || $e['checkout_hits'] < 0) {
                $this->issue('invalid_message', $member, 'attempts and hits are integers >= 0');
                continue;
            }
            if (isset($e['player']) === isset($e['side'])) {
                $this->issue('inconsistent_result', $member, 'exactly one of player or side');
                continue;
            }
            if ($e['checkout_hits'] > $e['checkout_attempts']) {
                $this->issue('inconsistent_result', $member, 'more hits than attempts');
            }
            if (isset($e['side'])) {
                $side = is_int($e['side']) && $e['side'] >= 1 && $e['side'] <= $this->n ? $e['side'] : null;
                $key = 's:' . ($side ?? '?');
                $sidesWithEntry[] = $side;
            } else {
                $key = is_array($e['player']) ? self::identity($e['player']) : '';
                $side = $this->identities[$key] ?? null;
                $playerSides[] = $side;
            }
            if ($side === null) {
                $this->issue('inconsistent_result', $member, 'unknown player or side');
            }
            if (isset($seen[$key])) {
                $this->issue('inconsistent_result', $member, 'second entry for the same player or side');
            }
            $seen[$key] = true;
        }
        if (array_intersect(array_filter($sidesWithEntry), array_filter($playerSides))) {
            $this->issue('inconsistent_result', 'checkout_stats', 'a side has a side entry and player entries');
        }
    }

    // ----------------------------------------------------------------- helpers

    private function timestamp(mixed $v, string $member, bool $required): void
    {
        if ($v === null && !$required) {
            return;
        }
        if (!is_string($v) || !preg_match(self::TS, $v) || !self::validTime($v)) {
            $this->issue('invalid_message', $member, "$member is a timestamp with time zone (RFC 3339)");
        }
    }

    /** Calendar date, hour 0-23, minute 0-59, second 0-60 (leap second), offset up to 23:59. */
    private static function validTime(string $v): bool
    {
        preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](\d{2}):(\d{2}))$/', $v, $m);
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[4] <= 23 && (int)$m[5] <= 59 && (int)$m[6] <= 60
            && (int)($m[7] ?? 0) <= 23 && (int)($m[8] ?? 0) <= 59;
    }

    private function uuid(mixed $v): void
    {
        if (!is_string($v) || !preg_match(self::UUID, $v)) {
            $this->issue('invalid_message', 'match_id', 'match_id is a UUID');
        }
    }

    private function positiveInt(mixed $v, string $member): void
    {
        if (!is_int($v) || $v < 1 || $v > Json::MAX_INT) {
            $this->issue('invalid_message', $member, "$member is an integer >= 1");
        }
    }

    private function text(mixed $v, int $min, int $max): bool
    {
        return is_string($v) && mb_check_encoding($v, 'UTF-8') && !preg_match('/[\x00-\x1F\x7F]/', $v)
            && mb_strlen($v, 'UTF-8') >= $min && mb_strlen($v, 'UTF-8') <= $max;
    }

    private function intList(mixed $v, int $len): bool
    {
        if (!is_array($v) || !array_is_list($v) || count($v) !== $len) {
            return false;
        }
        foreach ($v as $x) {
            if (!is_int($x) || $x < 0) {
                return false;
            }
        }
        return true;
    }
}