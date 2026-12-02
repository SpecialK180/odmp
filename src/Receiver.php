<?php

declare(strict_types=1);

namespace Odmp;

/**
 * In-memory receiver implementing the processing rules of section 9 (rules 1-8 and the order of checks of rule 11).
 */
final class Receiver
{
    /** @var array<string, array{revision: int, match: ?array, withdrawn: bool}> */
    private array $store = [];
    /** @var array<string, string> fixture_id => match_id */
    private array $fixtures = [];

    public function __construct(
        private Validator $validator = new Validator(),
        private Players $players = new Players(),
        private bool $idRequired = false,
    ) {
    }

    public function players(): Players
    {
        return $this->players;
    }

    /**
     * Steps 2-10 of section 9, rule 11, starting from the raw request body.
     * @return array{type: string, stale?: bool, revision?: int, code?: string, member?: string}
     */
    public function handleRaw(string $body, int $maxBytes = 1048576): array
    {
        if (strlen($body) > $maxBytes) {
            return ['type' => 'reject', 'code' => 'too_large', 'member' => ''];
        }
        [$env, $error] = Json::decode($body);
        if ($error !== null) {
            return ['type' => 'reject', 'code' => 'invalid_message', 'member' => '', 'message' => $error];
        }
        return $this->handle($env);
    }

    /**
     * Steps 4-10 of section 9, rule 11, for a decoded message.
     * @return array{type: string, stale?: bool, revision?: int, code?: string, member?: string}
     */
    public function handle(mixed $env): array
    {
        $issues = $this->validator->validateKey($env);
        if ($issues) {
            return ['type' => 'reject', 'code' => $issues[0]['code'], 'member' => $issues[0]['member']];
        }
        if ($env['type'] === 'player.create') {
            return $this->createPlayer($env);
        }
        $p = $env['payload'];
        $id = $p['match_id'];
        $kept = $this->store[$id]['revision'] ?? 0;
        if ($p['revision'] <= $kept) {
            return ['type' => 'ack', 'stale' => true, 'revision' => $kept];
        }
        $issues = $this->validator->validate($env);
        if ($issues) {
            return ['type' => 'reject', 'code' => $issues[0]['code'], 'member' => $issues[0]['member']];
        }
        if ($env['type'] !== 'match.deleted' && ($unknown = $this->unknownPlayer($p)) !== null) {
            return ['type' => 'reject', 'code' => 'unknown_player', 'member' => $unknown];
        }
        $fixture = $p['fixture_id'] ?? null;
        if ($fixture !== null && isset($this->fixtures[$fixture]) && $this->fixtures[$fixture] !== $id) {
            return ['type' => 'reject', 'code' => 'fixture_taken', 'member' => 'fixture_id'];
        }
        $this->releaseFixture($id);
        if ($env['type'] === 'match.deleted') {
            $this->store[$id] = ['revision' => $p['revision'], 'match' => null, 'withdrawn' => true];
        } else {
            $this->store[$id] = ['revision' => $p['revision'], 'match' => $p, 'withdrawn' => false];
            if ($fixture !== null) {
                $this->fixtures[$fixture] = $id;
            }
        }
        return ['type' => 'ack', 'stale' => false, 'revision' => $p['revision']];
    }

    /** Section 12, `player.create`; section 9, rule 11 without the revision and consistency steps. */
    private function createPlayer(array $env): array
    {
        $p = $env['payload'];
        $r = $this->players->create($env['source']['client'], $p['external_id'], $p['name']);
        if (isset($r['conflict'])) {
            return ['type' => 'reject', 'code' => 'player_conflict', 'member' => 'name', 'players' => $r['conflict']];
        }
        return ['type' => 'player.ack', 'created' => $r['created'], 'player' => $r['player']];
    }

    /** The member of the first player that is unknown (section 7.4; section 9, rule 11, step 9), or null. */
    private function unknownPlayer(array $m): ?string
    {
        foreach ($m['sides'] as $i => $side) {
            foreach ($side['players'] as $j => $pl) {
                if (isset($pl['id']) ? $this->players->find($pl['id']) === null : $this->idRequired) {
                    return "sides[$i].players[$j]";
                }
            }
        }
        return null;
    }

    private function releaseFixture(string $id): void
    {
        foreach ($this->fixtures as $f => $holder) {
            if ($holder === $id) {
                unset($this->fixtures[$f]);
            }
        }
    }

    public function match(string $id): ?array
    {
        return $this->store[$id]['match'] ?? null;
    }

    public function revision(string $id): ?int
    {
        return $this->store[$id]['revision'] ?? null;
    }

    public function isWithdrawn(string $id): bool
    {
        return $this->store[$id]['withdrawn'] ?? false;
    }
}
