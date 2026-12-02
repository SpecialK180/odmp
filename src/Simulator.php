<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Reference sender: plays a match dart by dart under the rules of section 7.2
 * with a simple seeded bot and produces a match payload at detail level `throws`.
 */
final class Simulator
{
    private const BOARD = [20, 1, 18, 4, 13, 6, 10, 15, 2, 17, 3, 19, 7, 16, 8, 11, 14, 9, 12, 5];

    private array $game;
    private array $sides;
    private array $skill;
    private int $visitsLeft;

    /**
     * @param array $game  `game` member of the match
     * @param array $sides `sides` member of the match
     * @param array $skill hit probability per side (index 0 = side 1)
     */
    public function __construct(array $game, array $sides, array $skill, int $seed)
    {
        $this->game = $game;
        $this->sides = $sides;
        $this->skill = $skill;
        mt_srand($seed);
    }

    /**
     * @param int|null $stopAfter stop after this many visits (in progress or abandoned)
     * @return array{legs: array, result: array, finished: bool}
     */
    public function play(?int $stopAfter = null, int $firstStarter = 1): array
    {
        $this->visitsLeft = $stopAfter ?? PHP_INT_MAX;
        $n = count($this->sides);
        $legs = [];
        $setScores = [];
        $sets = array_fill(0, $n, 0);
        $totals = array_fill(0, $n, 0);
        $setNo = $this->game['sets_to_win'] ? 1 : null;
        $setLegs = array_fill(0, $n, 0);
        $legNo = 0;
        $starter = $firstStarter;
        $prevWinner = null;
        while (true) {
            $legNo++;
            if ($legNo > 1) {
                $starter = $this->nextStarter($starter);
            }
            $leg = $this->playLeg($legNo, $setNo, $starter);
            $legs[] = $leg;
            if ($leg['ended_by'] === null) {
                return $this->finish($legs, $totals, $sets, $setScores, $setLegs, $setNo, false);
            }
            $prevWinner = $leg['winner_side'];
            if ($prevWinner !== null) {
                $totals[$prevWinner - 1]++;
                $setLegs[$prevWinner - 1]++;
            }
            if ($this->game['sets_to_win']) {
                if ($prevWinner !== null && $setLegs[$prevWinner - 1] === $this->game['legs_to_win']) {
                    $sets[$prevWinner - 1]++;
                    $setScores[] = $setLegs;
                    $setLegs = array_fill(0, $n, 0);
                    if ($sets[$prevWinner - 1] === $this->game['sets_to_win']) {
                        return $this->finish($legs, $totals, $sets, $setScores, null, $setNo, true);
                    }
                    $setNo++;
                    $legNo = 0;
                }
            } elseif (max($totals) === $this->game['legs_to_win']
                || ($this->game['max_legs'] && count($legs) === $this->game['max_legs'])) {
                return $this->finish($legs, $totals, null, null, null, null, true);
            }
            if ($this->visitsLeft <= 0) {
                return $this->finish($legs, $totals, $sets, $setScores, $setLegs, $setNo, false);
            }
        }
    }

    private function finish(array $legs, array $totals, ?array $sets, ?array $setScores, ?array $openSet, ?int $setNo, bool $done): array
    {
        if ($sets !== null && $openSet !== null && end($legs)['set'] === $setNo) {
            $setScores[] = $openSet;
        }
        $winners = null;
        if ($this->game['sets_to_win']) {
            // the simulator plays by the rules: a set is won by the side that reached legs_to_win in it
            $winners = array_map(function (array $row) {
                $side = array_search($this->game['legs_to_win'], $row, true);
                return $side === false ? null : $side + 1;
            }, $setScores);
        }
        $result = ['legs' => $totals, 'sets' => $this->game['sets_to_win'] ? $sets : null,
            'set_scores' => $this->game['sets_to_win'] ? $setScores : null,
            'set_winners' => $winners];
        return ['legs' => $legs, 'result' => $result, 'finished' => $done];
    }

    private function nextStarter(int $starter): int
    {
        $n = count($this->sides);
        // Sender-side choice, not part of the message: the sides take turns in the order of `sides`.
        return $starter % $n + 1;
    }

    private function playLeg(int $legNo, ?int $setNo, int $starter): array
    {
        $n = count($this->sides);
        $remaining = [];
        $entered = [];
        $playerIdx = array_fill(0, $n, 0);
        foreach ($this->sides as $i => $side) {
            $remaining[$i] = $side['start_score'] ?? $this->game['start_score'];
            $entered[$i] = $this->game['in'] === 'straight';
        }
        $visits = [];
        $round = 0;
        $turn = $starter - 1;
        $maxRounds = $this->game['max_rounds'];
        $leg = ['leg' => $legNo, 'set' => $setNo, 'starter_side' => $starter];
        while (true) {
            if ($this->visitsLeft <= 0) {
                return $leg + ['winner_side' => null, 'ended_by' => null, 'visits' => $visits];
            }
            $i = $turn % $n;
            $players = $this->sides[$i]['players'];
            $player = $players[$playerIdx[$i] % count($players)];
            $playerIdx[$i]++;
            $visit = $this->throwVisit($i, $remaining[$i], $entered[$i]);
            $remaining[$i] = $visit['remaining'];
            $visits[] = ['side' => $i + 1, 'player' => ['name' => $player['name']]] + $visit;
            $this->visitsLeft--;
            if ($visit['remaining'] === 0) {
                return $leg + ['winner_side' => $i + 1, 'ended_by' => 'checkout', 'visits' => $visits];
            }
            $turn++;
            if (($turn - ($starter - 1)) % $n === 0) {
                $round++;
                if ($maxRounds !== null && $round === $maxRounds) {
                    return $leg + ['winner_side' => $this->tieBreak($remaining), 'ended_by' => 'round_limit', 'visits' => $visits];
                }
            }
        }
    }

    private function tieBreak(array $remaining): ?int
    {
        $min = min($remaining);
        $keys = array_keys($remaining, $min, true);
        return count($keys) === 1 ? $keys[0] + 1 : null;
    }

    private function throwVisit(int $side, int $start, bool &$entered): array
    {
        $out = $this->game['out'];
        $bull = $this->game['bull'];
        $rem = $start;
        $in = $entered;
        $darts = [];
        for ($d = 0; $d < 3; $d++) {
            $sector = $this->hit($this->aim($rem, 3 - $d, $in), $this->skill[$side]);
            $darts[] = ['sector' => $sector];
            $value = Rules::sectorValue($sector, $bull);
            if (!$in) {
                if (!Rules::satisfies($this->game['in'], $sector, $bull)) {
                    continue;
                }
                $in = true;
            }
            $new = $rem - $value;
            if ($new < 0 || ($new === 1 && $out !== 'straight') || ($new === 0 && !Rules::satisfies($out, $sector, $bull))) {
                return ['score' => 0, 'remaining' => $start, 'bust' => true, 'darts_thrown' => 3, 'darts' => $darts];
            }
            $rem = $new;
            if ($rem === 0) {
                $entered = $in;
                return ['score' => $start, 'remaining' => 0, 'bust' => false, 'darts_thrown' => $d + 1, 'darts' => $darts];
            }
        }
        $entered = $in;
        return ['score' => $start - $rem, 'remaining' => $rem, 'bust' => false, 'darts_thrown' => 3, 'darts' => $darts];
    }

    private function aim(int $rem, int $dartsLeft, bool $in): string
    {
        $out = $this->game['out'];
        $bull = $this->game['bull'];
        if (!$in) {
            return $this->game['in'] === 'master' ? 'T20' : 'D20';
        }
        $finish = $this->oneDartFinish($rem, $out, $bull);
        if ($finish !== null) {
            return $finish;
        }
        if ($dartsLeft > 1 && $rem <= 110) {
            foreach ($this->setupTargets() as $t) {
                $left = $rem - Rules::sectorValue($t, $bull);
                if ($left > 1 && $this->oneDartFinish($left, $out, $bull) !== null) {
                    return $t;
                }
            }
        }
        return $rem >= 60 ? 'T20' : 'S' . min(20, max(1, $rem - 40 > 0 ? 20 : intdiv($rem, 2)));
    }

    private function setupTargets(): array
    {
        $t = [];
        for ($n = 20; $n >= 1; $n--) {
            $t[] = 'S' . $n;
        }
        for ($n = 20; $n >= 1; $n--) {
            $t[] = 'T' . $n;
        }
        $t[] = '25';
        return $t;
    }

    private function oneDartFinish(int $rem, string $out, string $bull): ?string
    {
        $candidates = [];
        if ($rem <= 40 && $rem % 2 === 0) {
            $candidates[] = 'D' . ($rem / 2);
        }
        if ($rem === 50) {
            $candidates[] = 'Bull';
        }
        if ($rem <= 60 && $rem % 3 === 0) {
            $candidates[] = 'T' . ($rem / 3);
        }
        if ($rem <= 20) {
            $candidates[] = 'S' . $rem;
        }
        if ($rem === 25) {
            $candidates[] = '25';
        }
        foreach ($candidates as $c) {
            if (Rules::sectorValue($c, $bull) === $rem && Rules::satisfies($out, $c, $bull)) {
                return $c;
            }
        }
        return null;
    }

    private function hit(string $target, float $skill): string
    {
        if (mt_rand() / mt_getrandmax() < $skill) {
            return $target;
        }
        if ($target === 'Bull' || $target === '25') {
            return mt_rand(0, 1) ? '25' : 'S' . self::BOARD[mt_rand(0, 19)];
        }
        $n = (int)substr($target, 1);
        $pos = array_search($n, self::BOARD, true);
        $roll = mt_rand(0, 9);
        if ($target[0] === 'D' && $roll < 3) {
            return 'None';
        }
        if ($roll < 6) {
            return 'S' . $n;
        }
        return 'S' . self::BOARD[($pos + ($roll < 8 ? 1 : 19)) % 20];
    }
}
