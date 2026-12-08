<?php
namespace ZoltaGaska\GameServer;

interface Simulation
{
    /** @return list<string> supported input actions */
    public function actions(): array;

    /** @param list<string> $members */
    public function initialState(array $members): array;

    /** Each member can apply at most one validated input per fixed server step. */
    public function step(array $state, array $members, array $inputs, float $dt): array;
    public function view(array $state, string $actorId, array $members): array;

    /** Null until the authoritative match ends. */
    public function result(array $state): ?array;
}
