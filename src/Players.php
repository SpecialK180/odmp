<?php

declare(strict_types=1);

namespace Odmp;

/**
 * Player register of a receiver (section 12). The receiver owns the players and assigns their `id`.
 */
final class Players
{
    /** @var array<string, array{id: string, name: string, external_id?: string, client?: string}> */
    private array $byId = [];
    private int $next = 1001;

    /** Adds a player in the receiver's own administration, without a sender. */
    public function add(string $name, ?string $client = null, ?string $externalId = null): array
    {
        $p = ['id' => 'p-' . $this->next++, 'name' => $name];
        if ($externalId !== null && $client !== null) {
            $p += ['external_id' => $externalId, 'client' => $client];
        }
        return $this->byId[$p['id']] = $p;
    }

    /**
     * `player.create` (section 12): the player of this `client` and `external_id` if there is one,
     * otherwise a new one, unless the name belongs to another player.
     * @return array{player: array, created: bool}|array{conflict: list<array>}
     */
    public function create(string $client, string $externalId, string $name): array
    {
        foreach ($this->byId as $p) {
            if (($p['client'] ?? null) === $client && ($p['external_id'] ?? null) === $externalId) {
                return ['player' => $p, 'created' => false];
            }
        }
        $same = array_values(array_filter($this->byId,
            fn($p) => Validator::normalizeName($p['name']) === Validator::normalizeName($name)));
        if ($same) {
            return ['conflict' => $same];
        }
        return ['player' => $this->add($name, $client, $externalId), 'created' => true];
    }

    public function find(string $id): ?array
    {
        return $this->byId[$id] ?? null;
    }

    /** @return list<array> */
    public function all(): array
    {
        return array_values($this->byId);
    }
}
