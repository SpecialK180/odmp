<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Builds the example messages: valid ones for every format, and invalid ones
 * derived from them, each with the answer a receiver is expected to give.
 */
final class Examples
{
    private const T0 = '2026-11-12T19:00:00Z';

    public static function game(array $over = []): array
    {
        return $over + ['start_score' => 501, 'in' => 'straight', 'out' => 'double', 'bull' => '25_50',
            'format' => 'best_of', 'legs_to_win' => 3, 'max_legs' => null, 'sets_to_win' => null,
            'max_rounds' => null];
    }

    public static function sides(array ...$teams): array
    {
        $sides = [];
        foreach ($teams as $i => $names) {
            $sides[] = ['side' => $i + 1, 'players' => array_map(fn($n) => ['name' => $n], $names)];
        }
        return $sides;
    }

    public static function uuid(string $seed): string
    {
        $h = md5($seed);
        return sprintf('%s-%s-4%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3),
            dechex(8 + hexdec($h[16]) % 4), substr($h, 17, 3), substr($h, 20, 12));
    }

    private static function at(int $minutes): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', strtotime(self::T0) + $minutes * 60);
    }

    public static function envelope(string $type, array $payload, int $minute, string $client = 'odmp-reference-sim'): array
    {
        return ['protocol' => 'odmp/1', 'type' => $type, 'sent_at' => self::at($minute),
            'source' => ['client' => $client, 'version' => '1.0.0', 'device' => 'board-4'],
            'payload' => $payload];
    }

    /**
     * Plays a match; tries seeds until $accept returns true for the outcome.
     */
    public static function simulate(string $name, array $game, array $sides, array $skill, ?int $stopAfter = null, ?callable $accept = null, int $starter = 1): array
    {
        for ($seed = 1; $seed < 5000; $seed++) {
            $play = (new Simulator($game, $sides, $skill, crc32($name) + $seed))->play($stopAfter, $starter);
            $outcome = self::outcome($play, $game, $stopAfter);
            if ($accept === null || $accept($outcome, $play)) {
                return [$play, $outcome];
            }
        }
        throw new \RuntimeException("no seed for $name");
    }

    private static function outcome(array $play, array $game, ?int $stopAfter): array
    {
        $r = $play['result'];
        if (!$play['finished']) {
            return ['outcome' => $stopAfter === null ? 'abandoned' : 'in_progress', 'winner_side' => null];
        }
        $counts = $game['sets_to_win'] ? $r['sets'] : $r['legs'];
        $top = max($counts);
        $leaders = array_keys($counts, $top, true);
        return count($leaders) === 1
            ? ['outcome' => 'won', 'winner_side' => $leaders[0] + 1]
            : ['outcome' => 'drawn', 'winner_side' => null];
    }

    public static function match(string $name, array $game, array $sides, array $play, array $outcome, int $revision = 1, array $extra = []): array
    {
        $m = ['match_id' => self::uuid($name), 'revision' => $revision, 'played_at' => self::at(0)];
        if ($outcome['outcome'] !== 'in_progress') {
            $m['ended_at'] = self::at(45);
        }
        $m += $extra;
        $m += ['detail_level' => 'throws', 'game' => $game, 'sides' => $sides,
            'result' => ['outcome' => $outcome['outcome'], 'winner_side' => $outcome['winner_side']] + $play['result'],
            'legs' => $play['legs']];
        return self::scoresOnly($m, true);
    }

    /** Converts darts with sectors into darts with scores only, as a points-only scorer sends them. */
    public static function scoresOnly(array $m, bool $keepSectors = false): array
    {
        $g = $m['game'];
        foreach ($m['legs'] as &$leg) {
            $entered = [];
            foreach ($leg['visits'] as &$v) {
                $in = $entered[$v['side']] ?? $g['in'] === 'straight';
                $play = Rules::playVisit(array_column($v['darts'], 'sector'), $v['remaining'] + $v['score'], $in, $g);
                foreach ($v['darts'] as $j => &$d) {
                    $d = $keepSectors ? $d + ['score' => $play['scores'][$j]] : ['score' => $play['scores'][$j]];
                }
                unset($d);
                $entered[$v['side']] = $play['entered'];
            }
            unset($v);
        }
        unset($leg);
        return $m;
    }

    public static function withoutDarts(array $m): array
    {
        foreach ($m['legs'] as &$leg) {
            foreach ($leg['visits'] as &$v) {
                unset($v['darts']);
            }
            unset($v);
        }
        unset($leg);
        $m['detail_level'] = 'visits';
        return $m;
    }

    public static function withoutPlayers(array $m): array
    {
        foreach ($m['legs'] as &$leg) {
            foreach ($leg['visits'] as &$v) {
                unset($v['player']);
            }
            unset($v);
        }
        unset($leg);
        return $m;
    }

    public static function resultOnly(array $m): array
    {
        unset($m['legs']);
        $m['detail_level'] = 'result';
        return $m;
    }

    /** @return array<string, array> name => envelope */
    public static function valid(): array
    {
        $e = [];
        $singles = self::sides(['Jane Doe'], ['John Doe']);
        $doubles = self::sides(['Jane Doe', 'Richard Roe'], ['John Doe', 'Jane Roe']);

        $g = self::game();
        $accept01 = fn($o, $p) => $o['outcome'] === 'won' && min($p['result']['legs']) === 1;
        [$p, $o] = self::simulate('01', $g, $singles, [0.42, 0.36], null, $accept01);
        $m01 = self::match('01', $g, $singles, $p, $o, 1, ['event' => 'Example League, Matchday 4', 'match_number' => '12']);
        $e['01-singles-501-throws-sectors'] = self::envelope('match.completed', $m01, 45);

        $m02 = self::scoresOnly(self::match('02', $g, $singles, $p, $o));
        $e['02-singles-501-throws-scores-only'] = self::envelope('match.completed', $m02 + ['checkout_stats' => [
            ['player' => ['name' => 'Jane Doe'], 'checkout_attempts' => 9, 'checkout_hits' => $p['result']['legs'][0]],
            ['player' => ['name' => 'John Doe'], 'checkout_attempts' => 7, 'checkout_hits' => $p['result']['legs'][1]],
        ]], 45, 'points-scorer');

        $m03 = self::withoutDarts(self::match('03', $g, $singles, $p, $o));
        $e['03-singles-501-visits'] = self::envelope('match.completed', $m03, 45, 'bridge-adapter');

        $m04 = self::resultOnly(self::match('04', self::game(['format' => 'first_to', 'legs_to_win' => 4]), $singles,
            ['legs' => [], 'result' => ['legs' => [4, 2], 'sets' => null, 'set_scores' => null, 'set_winners' => null]], ['outcome' => 'won', 'winner_side' => 1]));
        $e['04-singles-result-only'] = self::envelope('match.completed', $m04, 45, 'manual-entry');

        [$p, $o] = self::simulate('05', $g, $doubles, [0.4, 0.4], null, fn($o) => $o['outcome'] === 'won');
        $e['05-doubles-throws-players'] = self::envelope('match.completed', self::match('05', $g, $doubles, $p, $o), 45);
        $m06 = self::withoutPlayers(self::withoutDarts(self::match('06', $g, $doubles, $p, $o)));
        $e['06-doubles-visits-no-thrower'] = self::envelope('match.completed', $m06 + ['checkout_stats' => [
            ['side' => 1, 'checkout_attempts' => 10, 'checkout_hits' => $p['result']['legs'][0]],
            ['side' => 2, 'checkout_attempts' => 8, 'checkout_hits' => $p['result']['legs'][1]],
        ]], 45, 'bridge-adapter');

        $threeSides = self::sides(['Jane Doe'], ['John Doe'], ['Richard Roe']);
        $g = self::game(['format' => 'first_to', 'legs_to_win' => 3, 'max_legs' => 3]);
        [$p, $o] = self::simulate('07', $g, $threeSides, [0.4, 0.38, 0.36], null, fn($o) => $o['outcome'] === 'won');
        $e['07-three-sides'] = self::envelope('match.completed', self::match('07', $g, $threeSides, $p, $o), 45);

        $g = self::game(['start_score' => 301, 'in' => 'double', 'legs_to_win' => 2]);
        [$p, $o] = self::simulate('08', $g, $singles, [0.4, 0.4], null, fn($o) => $o['outcome'] === 'won');
        $e['08-301-double-in-double-out'] = self::envelope('match.completed', self::match('08', $g, $singles, $p, $o), 45);
        $e['08b-301-double-in-scores-only'] = self::envelope('match.completed', self::scoresOnly(self::match('08b', $g, $singles, $p, $o)), 45, 'points-scorer');

        $g = self::game(['start_score' => 170, 'in' => 'master', 'out' => 'master', 'bull' => '50_50', 'legs_to_win' => 2]);
        [$p, $o] = self::simulate('09', $g, $singles, [0.45, 0.45], null, fn($o) => $o['outcome'] === 'won');
        $e['09-master-in-out-bull-50-50'] = self::envelope('match.completed', self::match('09', $g, $singles, $p, $o), 45);

        $g = self::game(['start_score' => 101, 'format' => 'first_to', 'legs_to_win' => 2, 'sets_to_win' => 2]);
        [$p, $o] = self::simulate('10', $g, $singles, [0.45, 0.45], null, fn($o) => $o['outcome'] === 'won');
        $e['10-sets-first-to-2'] = self::envelope('match.completed', self::match('10', $g, $singles, $p, $o), 45);

        $g = self::game(['start_score' => 101, 'legs_to_win' => 4, 'max_legs' => 6]);
        [$p, $o] = self::simulate('11', $g, $singles, [0.45, 0.45], null, fn($o) => $o['outcome'] === 'drawn');
        $e['11-best-of-6-drawn'] = self::envelope('match.completed', self::match('11', $g, $singles, $p, $o), 45);

        $g = self::game(['legs_to_win' => 2, 'max_rounds' => 3]);
        [$p, $o] = self::simulate('12', $g, $singles, [0.4, 0.4], null, fn($o) => $o['outcome'] === 'won');
        $e['12-round-limit'] = self::envelope('match.completed', self::match('12', $g, $singles, $p, $o), 45);

        $g = self::game();
        [$p, $o] = self::simulate('13', $g, $singles, [0.4, 0.4], 25, fn($o, $p) => !$p['finished']);
        $o['outcome'] = 'abandoned';
        $p = self::abandon($p);
        $e['13-abandoned'] = self::envelope('match.completed', self::match('13', $g, $singles, $p, $o), 45);

        $hc = $singles;
        $hc[0]['start_score'] = 401;
        $g = self::game(['legs_to_win' => 2]);
        [$p, $o] = self::simulate('14', $g, $hc, [0.38, 0.45], null, fn($o) => $o['outcome'] === 'won');
        $e['14-handicap'] = self::envelope('match.completed', self::match('14', $g, $hc, $p, $o), 45);

        $g = self::game(['start_score' => 101, 'in' => 'straight', 'out' => 'straight', 'legs_to_win' => 2]);
        [$p, $o] = self::simulate('15', $g, $singles, [0.4, 0.4], null, fn($o) => $o['outcome'] === 'won');
        $e['15-straight-out-101'] = self::envelope('match.completed', self::match('15', $g, $singles, $p, $o), 45);

        [$p, $o] = self::simulate('01', self::game(), $singles, [0.42, 0.36], null, $accept01);
        $m16 = self::withoutDarts(self::match('16', self::game(), $singles, $p, $o, 1, [
            'event' => 'Example League, Matchday 4', 'match_number' => '12', 'fixture_id' => 'fx-2026-04-12', 'ranked' => true]));
        $m16['played_at'] = '2026-11-12T20:00:00+01:00';
        $m16['ended_at'] = '2026-11-12T20:45:00+01:00';
        $e['16-fixture-ranked-local-time'] = self::envelope('match.completed', $m16, 45);

        // retirement during a leg: the open leg is abandoned, the sender awards the match
        $g = self::game();
        [$p, $o] = self::simulate('17', $g, $singles, [0.42, 0.36], 40, fn($o, $p) => !$p['finished']
            && end($p['legs'])['ended_by'] === null && end($p['legs'])['visits']
            && $p['result']['legs'][0] !== $p['result']['legs'][1]);
        $leader = $p['result']['legs'][0] > $p['result']['legs'][1] ? 1 : 2;
        $m17 = self::match('17', $g, $singles, self::abandon($p), ['outcome' => 'won', 'winner_side' => $leader]);
        $e['17-won-after-retirement-mid-leg'] = self::envelope('match.completed', $m17, 45);

        // snapshot sent as soon as the match is created, before the bull-off
        $m18 = self::match('18', $g, $singles, ['legs' => [], 'result' => ['legs' => [0, 0], 'sets' => null,
            'set_scores' => null, 'set_winners' => null]], ['outcome' => 'in_progress', 'winner_side' => null]);
        $e['18-created-before-first-dart'] = self::envelope('match.updated', $m18, 0);

        // sets in progress: the open set has no winner yet
        $gs = self::game(['start_score' => 101, 'format' => 'first_to', 'legs_to_win' => 2, 'sets_to_win' => 3]);
        [$p, $o] = self::simulate('19', $gs, $singles, [0.45, 0.45], 12, fn($o, $p) => !$p['finished']
            && end($p['legs'])['set'] >= 2 && end($p['result']['set_winners']) === null);
        $e['19-sets-in-progress'] = self::envelope('match.updated', self::match('19', $gs, $singles, $p, $o), 20);

        // a new player is created at the receiver, which assigns the id (section 12)
        $e['21-player-create'] = self::envelope('player.create',
            ['name' => 'Jane Doe', 'external_id' => 'scorer-7'], 3, 'example-sender');

        // players named by the receiver's ids, in the sides and in every visit
        $ids = ['Jane Doe' => 'p-1001', 'John Doe' => 'p-1002'];
        [$p, $o] = self::simulate('22', $g, $singles, [0.42, 0.36], null, $accept01);
        $m22 = self::scoresOnly(self::match('22', $g, $singles, $p, $o));
        foreach ($m22['sides'] as &$side) {
            $side['players'] = array_map(fn($pl) => ['id' => $ids[$pl['name']], 'name' => $pl['name']], $side['players']);
        }
        unset($side);
        foreach ($m22['legs'] as &$leg) {
            foreach ($leg['visits'] as &$v) {
                $v['player'] = ['id' => $ids[$v['player']['name']]];
            }
            unset($v);
        }
        unset($leg);
        $e['22-singles-player-ids'] = self::envelope('match.completed', $m22, 45, 'example-sender');

        // a bridge that reads a display: names as shown, no ids, no ranked statement, result only
        $m23 = self::resultOnly(self::match('23', self::game(['format' => 'first_to', 'legs_to_win' => 3]),
            self::sides(['Zoë R.'], ['jane d.']),
            ['legs' => [], 'result' => ['legs' => [1, 3], 'sets' => null, 'set_scores' => null, 'set_winners' => null]],
            ['outcome' => 'won', 'winner_side' => 2]));
        $e['23-scraper-names-only'] = self::envelope('match.completed', $m23, 50, 'display-scraper');

        return $e + self::live();
    }

    public static function abandon(array $play): array
    {
        $last = count($play['legs']) - 1;
        if ($play['legs'][$last]['ended_by'] === null) {
            $play['legs'][$last]['ended_by'] = 'abandoned';
        }
        return $play;
    }

    /** A live sequence: snapshots of one match after visits 1, 2, 10, 40 and the final message. */
    public static function live(): array
    {
        $sides = self::sides(['Jane Doe'], ['John Doe']);
        $g = self::game();
        $out = [];
        $rev = 0;
        foreach ([1, 2, 10, 40] as $k => $visits) {
            [$p, $o] = self::simulate('live', $g, $sides, [0.42, 0.36], $visits, fn() => true);
            $m = self::match('live', $g, $sides, $p, $o, ++$rev);
            $out[sprintf('20-live-%d-updated-after-%d-visits', $k + 1, $visits)] = self::envelope('match.updated', $m, $visits);
        }
        $out['20-live-4b-open-visit'] = self::envelope('match.updated', self::openVisitSnapshot($g, $sides, ++$rev), 41);
        [$p, $o] = self::simulate('live', $g, $sides, [0.42, 0.36], null, fn() => true);
        $out['20-live-5-completed'] = self::envelope('match.completed', self::match('live', $g, $sides, $p, $o, ++$rev), 45);
        $corr = self::match('live', $g, $sides, $p, $o, ++$rev);
        $corr['sides'][1]['players'][0]['name'] = 'John R. Doe';
        foreach ($corr['legs'] as &$leg) {
            foreach ($leg['visits'] as &$v) {
                if ($v['side'] === 2) {
                    $v['player']['name'] = 'John R. Doe';
                }
            }
            unset($v);
        }
        unset($leg);
        $out['20-live-6-corrected-name'] = self::envelope('match.corrected', $corr, 60);
        $out['20-live-7-deleted'] = self::envelope('match.deleted', ['match_id' => self::uuid('live'), 'revision' => ++$rev], 70);
        return $out;
    }

    /** Snapshot after 41+ visits whose last visit is still being thrown (one dart so far). */
    private static function openVisitSnapshot(array $g, array $sides, int $rev): array
    {
        for ($stop = 41; $stop < 80; $stop++) {
            [$p, $o] = self::simulate('live', $g, $sides, [0.42, 0.36], $stop, fn() => true);
            $m = self::match('live', $g, $sides, $p, $o, $rev);
            $l = count($m['legs']) - 1;
            $leg = &$m['legs'][$l];
            $v = &$leg['visits'][count($leg['visits']) - 1];
            $before = $v['remaining'] + $v['score'];
            $first = $v['darts'][0]['score'];
            if ($leg['ended_by'] !== null || $v['bust'] || $before - $first <= 1) {
                unset($leg, $v);
                continue;
            }
            $v = ['side' => $v['side'], 'player' => $v['player'], 'score' => $first, 'remaining' => $before - $first,
                'bust' => false, 'darts_thrown' => 1, 'darts' => [$v['darts'][0]], 'open' => true];
            unset($leg, $v);
            return $m;
        }
        throw new \RuntimeException('no open visit snapshot');
    }

    /**
     * Messages that break the rules of darts but are consistent: the receiver accepts them,
     * because the rules are the sender's responsibility (section 3).
     */
    public static function acceptedCases(): array
    {
        return [
            ['impossible-dart-score-23', '02', fn(&$e) => self::retargetDart($e, 23)],
            ['unknown-member-next-starter-ignored', '04', fn(&$e) => $e['payload']['game']['next_starter'] = 'fixed'],
            ['impossible-visit-score-179', '03', fn(&$e) => self::retargetVisit($e, 179)],
            ['bogey-checkout-169', '03', fn(&$e) => self::retargetCheckout($e, 169)],
            ['single-checkout-under-double-out', '01', fn(&$e) => self::singleCheckout($e)],
            ['out-of-turn', '03', fn(&$e) => $e['payload']['legs'][0]['starter_side'] = 3 - $e['payload']['legs'][0]['starter_side']],
            // game is information; the sender states the course and the outcome
            ['awarded-after-retirement-2-1', '04', fn(&$e) => $e['payload']['result']['legs'] = [2, 1]],
            ['leg-after-match-decided', '03', fn(&$e) => self::extraLeg($e)],
            ['drawn-with-fewer-legs', '11', function (&$e) {
                $leg = array_pop($e['payload']['legs']);
                if ($leg['winner_side'] !== null) {
                    $e['payload']['result']['legs'][$leg['winner_side'] - 1]--;
                }
            }],
            ['round-limit-leg-shorter-than-max-rounds', '12', fn(&$e) => array_pop($e['payload']['legs'][0]['visits'])],
            ['in-progress-past-legs-to-win', '04', function (&$e) {
                $e['type'] = 'match.updated';
                $e['payload']['result']['outcome'] = 'in_progress';
                $e['payload']['result']['winner_side'] = null;
                unset($e['payload']['ended_at']);
            }],
            ['max-legs-below-legs-to-win', '11', fn(&$e) => $e['payload']['game']['max_legs'] = 3],
            ['max-legs-with-sets', '10', fn(&$e) => $e['payload']['game']['max_legs'] = 5],
        ];
    }

    /**
     * Invalid messages: [name, base example, mutation, expected code].
     */
    public static function invalidCases(): array
    {
        $legs = fn(array &$e) => count($e['payload']['legs']) - 1;
        return [
            ['protocol-version', '01', fn(&$e) => $e['protocol'] = 'odmp/2', 'unsupported_version'],
            ['leg-without-starter-side', '03', function (&$e) { unset($e['payload']['legs'][1]['starter_side']); }, 'invalid_message'],
            ['unknown-type', '01', fn(&$e) => $e['type'] = 'match.started', 'unsupported_capability'],
            ['sent-at-without-zone', '01', fn(&$e) => $e['sent_at'] = '2026-11-12T20:00:00', 'invalid_message'],
            ['missing-client', '01', function (&$e) { unset($e['source']['client']); }, 'invalid_message'],
            ['bad-match-id', '01', fn(&$e) => $e['payload']['match_id'] = 'match-12', 'invalid_message'],
            ['match-id-uppercase', '01', fn(&$e) => $e['payload']['match_id'] = strtoupper($e['payload']['match_id']), 'invalid_message'],
            ['sent-at-out-of-range', '01', fn(&$e) => $e['sent_at'] = '2026-13-45T25:61:00+01:00', 'invalid_message'],
            ['revision-zero', '01', fn(&$e) => $e['payload']['revision'] = 0, 'invalid_message'],
            ['ranked-not-boolean', '16', fn(&$e) => $e['payload']['ranked'] = 'yes', 'invalid_message'],
            ['unknown-detail-level', '01', fn(&$e) => $e['payload']['detail_level'] = 'stats', 'unsupported_capability'],
            ['unknown-in-rule', '01', fn(&$e) => $e['payload']['game']['in'] = 'triple', 'unsupported_rules'],
            ['start-score-out-of-range', '01', fn(&$e) => $e['payload']['game']['start_score'] = 1, 'unsupported_rules'],
            ['duplicate-player', '01', fn(&$e) => $e['payload']['sides'][1]['players'][0]['name'] = ' jane  DOE ', 'invalid_message'],
            ['sides-numbered-with-gap', '04', fn(&$e) => $e['payload']['sides'][1]['side'] = 3, 'invalid_message'],
            ['updated-with-final-outcome', '01', fn(&$e) => $e['type'] = 'match.updated', 'inconsistent_result'],
            ['completed-in-progress', '20-live-3-updated-after-10-visits', fn(&$e) => $e['type'] = 'match.completed', 'inconsistent_result'],
            ['ended-at-while-in-progress', '20-live-3-updated-after-10-visits', fn(&$e) => $e['payload']['ended_at'] = '2026-11-12T19:30:00Z', 'inconsistent_result'],
            ['ended-at-before-played-at', '16', fn(&$e) => $e['payload']['ended_at'] = '2026-11-12T19:30:00+01:00', 'inconsistent_result'],
            ['winner-in-draw', '11', fn(&$e) => $e['payload']['result']['winner_side'] = 1, 'inconsistent_result'],
            ['result-legs-mismatch-visits', '03', fn(&$e) => $e['payload']['result']['legs'][1]++, 'inconsistent_result'],
            ['remaining-wrong', '03', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['remaining'] -= 5, 'inconsistent_result'],
            ['bust-with-score', '03', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['bust'] = true, 'inconsistent_result'],
            ['visit-score-181', '03', function (&$e) {
                $e['payload']['legs'][0]['visits'][0]['score'] = 181;
                $e['payload']['legs'][0]['visits'][0]['remaining'] = 320;
            }, 'invalid_message'],
            ['darts-thrown-2-without-finish', '03', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['darts_thrown'] = 2, 'inconsistent_result'],
            ['visit-after-checkout', '03', fn(&$e) => self::visitAfterCheckout($e), 'inconsistent_result'],
            ['dart-sum-wrong', '02', fn(&$e) => self::mutateFirstNonBust($e, fn(&$v) => $v['darts'][0]['score'] = $v['darts'][0]['score'] === 0 ? 1 : 0), 'inconsistent_result'],
            ['dart-without-score', '01', function (&$e) { unset($e['payload']['legs'][0]['visits'][0]['darts'][0]['score']); }, 'invalid_message'],
            ['dart-score-61', '02', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['darts'][0]['score'] = 61, 'invalid_message'],
            ['unknown-sector', '01', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['darts'][0]['sector'] = 'T25', 'invalid_message'],
            ['player-not-in-side', '05', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['player']['name'] = 'Jane Roe', 'inconsistent_result'],
            ['checkout-hits-above-attempts', '02', fn(&$e) => $e['payload']['checkout_stats'][0]['checkout_hits'] = 99, 'inconsistent_result'],
            ['checkout-stats-player-and-side', '02', fn(&$e) => $e['payload']['checkout_stats'][0]['side'] = 1, 'inconsistent_result'],
            ['checkout-hits-contradict-visits', '06', fn(&$e) => $e['payload']['checkout_stats'][0]['checkout_hits'] = 0, 'inconsistent_result'],
            ['sets-more-than-set-scores', '10', fn(&$e) => $e['payload']['result']['sets'][0] = 9, 'inconsistent_result'],
            ['checkout-stats-twice-for-player', '02', fn(&$e) => $e['payload']['checkout_stats'][1]['player'] = $e['payload']['checkout_stats'][0]['player'], 'inconsistent_result'],
            ['open-leg-in-finished-match', '13', fn(&$e) => $e['payload']['legs'][$legs($e)]['ended_by'] = null, 'inconsistent_result'],
            ['set-scores-mismatch', '10', fn(&$e) => $e['payload']['result']['set_scores'][0] = array_reverse($e['payload']['result']['set_scores'][0]), 'inconsistent_result'],
            ['open-visit-in-completed-match', '01', fn(&$e) => $e['payload']['legs'][$legs($e)]['visits'][0]['open'] = true, 'inconsistent_result'],
            ['open-visit-with-bust', '20-live-4b-open-visit', function (&$e) use ($legs) {
                $leg = &$e['payload']['legs'][$legs($e)];
                $leg['visits'][count($leg['visits']) - 1]['bust'] = true;
            }, 'inconsistent_result'],
            ['open-visit-not-last', '20-live-4b-open-visit', fn(&$e) => $e['payload']['legs'][0]['visits'][0]['open'] = true, 'inconsistent_result'],
            ['abandoned-leg-in-match-in-progress', '20-live-3-updated-after-10-visits', fn(&$e) => $e['payload']['legs'][$legs($e)]['ended_by'] = 'abandoned', 'inconsistent_result'],
            ['abandoned-leg-not-last', '17', function (&$e) {
                $w = $e['payload']['legs'][0]['winner_side'];
                $e['payload']['legs'][0]['ended_by'] = 'abandoned';
                $e['payload']['legs'][0]['winner_side'] = null;
                $e['payload']['result']['legs'][$w - 1]--;
            }, 'inconsistent_result'],
            ['set-winners-missing', '10', function (&$e) { unset($e['payload']['result']['set_winners']); }, 'invalid_message'],
            ['set-winners-unknown-side', '10', fn(&$e) => $e['payload']['result']['set_winners'][0] = 3, 'invalid_message'],
            ['set-winners-count', '10', fn(&$e) => array_pop($e['payload']['result']['set_winners']), 'inconsistent_result'],
            ['sets-contradict-set-winners', '10', fn(&$e) => $e['payload']['result']['set_winners'] = array_map(fn($w) => $w === null ? null : 3 - $w, $e['payload']['result']['set_winners']), 'inconsistent_result'],
            ['set-winners-without-sets', '01', fn(&$e) => $e['payload']['result']['set_winners'] = [1], 'invalid_message'],
            ['revision-as-float', '01', fn(&$e) => $e['payload']['revision'] = 1.0, 'invalid_message'],
            ['revision-above-2-53', '01', fn(&$e) => $e['payload']['revision'] = Json::MAX_INT + 1, 'invalid_message'],
            ['name-with-control-character', '04', fn(&$e) => $e['payload']['sides'][1]['players'][0]['name'] = "John\tDoe", 'invalid_message'],
            ['player-create-without-external-id', '21', function (&$e) { unset($e['payload']['external_id']); }, 'invalid_message'],
            ['player-create-name-only-whitespace', '21', fn(&$e) => $e['payload']['name'] = "\u{00A0} ", 'invalid_message'],
            ['player-id-empty', '22', fn(&$e) => $e['payload']['sides'][0]['players'][0]['id'] = '', 'invalid_message'],
            ['name-only-whitespace', '04', fn(&$e) => $e['payload']['sides'][1]['players'][0]['name'] = "\u{00A0} ", 'invalid_message'],
        ];
    }

    private static function eachVisit(array &$e, callable $pick): void
    {
        foreach ($e['payload']['legs'] as &$leg) {
            foreach ($leg['visits'] as &$v) {
                if ($pick($v, $leg)) {
                    return;
                }
            }
            unset($v);
        }
    }

    private static function mutateFirstNonBust(array &$e, callable $f): void
    {
        self::eachVisit($e, function (&$v) use ($f) {
            if (!$v['bust'] && $v['score'] > 0) {
                $f($v);
                return true;
            }
            return false;
        });
    }

    private static function singleCheckout(array &$e): void
    {
        self::eachVisit($e, function (&$v) {
            $last = count($v['darts']) - 1;
            $sector = $v['darts'][$last]['sector'];
            $value = 2 * (int)substr($sector, 1);
            if ($v['remaining'] !== 0 || $sector[0] !== 'D' || ($value > 20 && $value % 3 !== 0)) {
                return false;
            }
            $v['darts'][$last]['sector'] = $value <= 20 ? 'S' . $value : 'T' . ($value / 3);
            return true;
        });
    }

    /** Sets one dart to an impossible score and balances it with the next dart, so the visit sum stays. */
    private static function retargetDart(array &$e, int $score): void
    {
        self::eachVisit($e, function (&$v) use ($score) {
            if ($v['bust'] || count($v['darts'] ?? []) < 2) {
                return false;
            }
            $delta = $score - $v['darts'][0]['score'];
            $next = $v['darts'][1]['score'] - $delta;
            if ($next < 0 || !isset(Rules::dartScores()[$next])) {
                return false;
            }
            $v['darts'][0]['score'] = $score;
            $v['darts'][1]['score'] = $next;
            return true;
        });
    }

    /** Sets one visit to $score and balances it with a later visit of the same side, so the leg still adds up. */
    private static function retargetVisit(array &$e, int $score): void
    {
        $reachable = Rules::visitScores(3);
        foreach ($e['payload']['legs'] as &$leg) {
            foreach ($leg['visits'] as $a => $va) {
                foreach ($leg['visits'] as $b => $vb) {
                    if ($b <= $a || $vb['side'] !== $va['side'] || $va['bust'] || $vb['bust'] || $va['remaining'] === 0 || $vb['remaining'] === 0) {
                        continue;
                    }
                    $rest = $vb['score'] - ($score - $va['score']);
                    if ($rest >= 0 && isset($reachable[$rest]) && $va['remaining'] - ($score - $va['score']) >= 2) {
                        $leg['visits'][$a]['score'] = $score;
                        $leg['visits'][$b]['score'] = $rest;
                        self::reflow($e);
                        return;
                    }
                }
            }
        }
    }

    /** Turns a checkout into $value by moving points from an earlier visit of the winner. */
    private static function retargetCheckout(array &$e, int $value): void
    {
        $reachable = Rules::visitScores(3);
        foreach ($e['payload']['legs'] as &$leg) {
            if ($leg['ended_by'] !== 'checkout') {
                continue;
            }
            $last = count($leg['visits']) - 1;
            $delta = $value - $leg['visits'][$last]['score'];
            foreach ($leg['visits'] as $k => $v) {
                if ($k < $last && $v['side'] === $leg['winner_side'] && !$v['bust']
                    && $v['score'] - $delta >= 0 && isset($reachable[$v['score'] - $delta])) {
                    $leg['visits'][$k]['score'] -= $delta;
                    $leg['visits'][$last]['score'] = $value;
                    $leg['visits'][$last]['darts_thrown'] = 3;
                    self::reflow($e);
                    return;
                }
            }
        }
    }

    /** Appends a visit of the other side after the checkout of the first leg. */
    private static function visitAfterCheckout(array &$e): void
    {
        $leg = &$e['payload']['legs'][0];
        $other = 3 - $leg['winner_side'];
        $prev = null;
        foreach ($leg['visits'] as $v) {
            if ($v['side'] === $other) {
                $prev = $v;
            }
        }
        $leg['visits'][] = ['side' => $other, 'player' => $prev['player'], 'score' => 0,
            'remaining' => $prev['remaining'], 'bust' => false, 'darts_thrown' => 3];
    }

    /** Appends a leg won by the loser after the match was already decided. */
    private static function extraLeg(array &$e): void
    {
        $legs = &$e['payload']['legs'];
        $loser = 3 - $e['payload']['result']['winner_side'];
        foreach ($legs as $leg) {
            if ($leg['winner_side'] === $loser) {
                $leg['leg'] = count($legs) + 1;
                $legs[] = $leg;
                $e['payload']['result']['legs'][$loser - 1]++;
                return;
            }
        }
    }

    /** Recomputes `remaining` after manual score changes, so only the targeted rule fails. */
    private static function reflow(array &$e): void
    {
        foreach ($e['payload']['legs'] as &$leg) {
            $rem = [];
            foreach ($e['payload']['sides'] as $s) {
                $rem[$s['side']] = $s['start_score'] ?? $e['payload']['game']['start_score'];
            }
            foreach ($leg['visits'] as &$v) {
                $v['remaining'] = $rem[$v['side']] - $v['score'];
                $rem[$v['side']] = $v['remaining'];
            }
            unset($v);
        }
    }
}
