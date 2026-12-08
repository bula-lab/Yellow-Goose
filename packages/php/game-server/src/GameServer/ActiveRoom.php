<?php
namespace ZoltaGaska\GameServer;

/** In-memory state for exactly one lease epoch. Only checkpoint() fields survive takeover. */
final class ActiveRoom
{
    public array $queue = [];
    public array $accepted;
    public array $applied;
    public array $state;
    public int $tick;
    public ?int $durableTick;
    public array $history = [];
    public int $idleTicks = 0;

    public function __construct(public string $id, public int $epoch, public string $matchId, public array $members,
        ?array $saved, Simulation $simulation)
    {
        if ($saved !== null && ($saved['version'] ?? null) !== 1) throw new \UnexpectedValueException('Unsupported checkpoint version.');
        $this->tick = $saved['tick'] ?? 0;
        $this->durableTick = $saved['tick'] ?? null;
        $this->applied = $saved['sequence'] ?? [];
        $this->accepted = $saved['acceptedSequence'] ?? $this->applied;
        $this->state = $saved['state'] ?? $simulation->initialState($members);
    }

    public function checkpoint(bool $finished = false): array
    {
        $saved = ['version' => 1, 'tick' => $this->tick, 'sequence' => $this->applied, 'state' => $this->state];
        // The final epoch stays visible to reconnecting players even after pending inputs are discarded.
        if ($finished) $saved['acceptedSequence'] = $this->accepted;
        return $saved;
    }
}
