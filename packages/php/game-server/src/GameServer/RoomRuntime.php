<?php
namespace ZoltaGaska\GameServer;

use ZoltaGaska\Http\HttpException;
use ZoltaGaska\Realtime\{Peer, Tickets, WireHandler};

final class RoomRuntime implements WireHandler
{
    private string $worker;
    private array $peers = [];
    /** @var array<string,ActiveRoom> */
    private array $active = [];

    public function __construct(private Tickets $tickets, private RoomStore $rooms, private Simulation $simulation,
        private int $tickHz = 20, private int $snapshotEvery = 2, private int $checkpointEvery = 20, private int $historyLimit = 32)
    {
        if ($tickHz < 1 || $tickHz > 100 || min($snapshotEvery, $checkpointEvery, $historyLimit) < 1 || $historyLimit > 256) {
            throw new \InvalidArgumentException('Invalid room timing.');
        }
        $this->worker = bin2hex(random_bytes(16));
    }

    public function open(Peer $peer, string $origin): void
    {
        $this->peers[spl_object_id($peer)] = ['peer' => $peer, 'origin' => $origin, 'room' => null, 'actor' => null];
        $peer->send(['type' => 'hello', 'version' => 1]);
    }

    public function detach(Peer $peer): void { unset($this->peers[spl_object_id($peer)]); }

    public function frame(Peer $peer, array $message): void
    {
        $connection = $this->peers[spl_object_id($peer)] ?? null;
        if ($connection === null) return;
        try {
            if ($connection['room'] === null) {
                $this->authenticate($peer, $connection['origin'], $message);
                return;
            }
            $room = $this->active[$connection['room']];
            $actor = $connection['actor'];
            if (!$this->rooms->authorized($actor, $room->id)) throw new HttpException(403, 'Access denied.');
            $this->rooms->assertLease($room->id, $this->worker, $room->epoch);
            $this->acceptInput($peer, $room, $actor, $message);
        } catch (HttpException) {
            $this->reject($peer, 'access_denied', 1008);
        } catch (LostLease) {
            $roomId = $this->peers[spl_object_id($peer)]['room'] ?? null;
            if ($roomId === null) $this->reject($peer, 'room_busy', 1013);
            else $this->loseRoom($roomId);
        }
    }

    private function authenticate(Peer $peer, string $origin, array $message): void
    {
        if (($message['type'] ?? null) !== 'auth' || ($message['version'] ?? null) !== 1
            || !is_string($message['ticket'] ?? null) || !is_string($message['roomId'] ?? null)
            || array_diff_key($message, array_flip(['type', 'version', 'ticket', 'roomId', 'cursor']))) {
            throw new HttpException(403, 'Invalid authentication frame.');
        }
        $id = $message['roomId'];
        $actor = $this->tickets->consume($message['ticket'], $id, $origin);
        $room = $this->active[$id] ?? null;
        $finished = false;
        if ($room === null) {
            $lease = $this->rooms->acquire($id, $this->worker);
            $room = new ActiveRoom($id, $lease['epoch'], $lease['matchId'], $this->rooms->members($id), $lease['checkpoint'], $this->simulation);
            $finished = $lease['finished'];
            if (!$finished) $this->active[$id] = $room;
        } else {
            $this->rooms->assertLease($id, $this->worker, $room->epoch);
        }
        if (!$this->rooms->authorized($actor, $id)) throw new HttpException(403, 'Access denied.');
        // One stream per actor prevents input sequences from competing across tabs.
        foreach ($this->peers as $connection) {
            if ($connection['room'] === $id && $connection['actor'] === $actor) $this->reject($connection['peer'], 'replaced', 1008);
        }
        $key = spl_object_id($peer);
        $this->peers[$key]['room'] = $id;
        $this->peers[$key]['actor'] = $actor;
        $authenticated = ['type' => 'authenticated', 'version' => 1, 'roomId' => $id, 'actorId' => $actor, 'matchId' => $room->matchId,
            'epoch' => $room->epoch, 'sequence' => $room->accepted[$actor] ?? 0];
        if (!$this->publish($peer, $room, $actor, $authenticated, $finished)) return;
        $this->resume($peer, $room, $actor, $message['cursor'] ?? null, $finished);
        if ($finished && isset($this->peers[$key])) $this->deliverResult($peer, $room, $actor, $this->rooms->readResult($actor, $id));
    }

    private function acceptInput(Peer $peer, ActiveRoom $room, string $actor, array $message): void
    {
        $axes = $message['axes'] ?? null;
        $valid = ($message['type'] ?? null) === 'input' && is_int($message['sequence'] ?? null)
            && $message['sequence'] >= 1 && $message['sequence'] <= 9007199254740991
            && !array_diff_key($message, array_flip(['type', 'sequence', 'axes', 'action']))
            && is_array($axes) && count($axes) === 2 && $this->axis($axes['x'] ?? null) && $this->axis($axes['z'] ?? null)
            && (!array_key_exists('action', $message) || in_array($message['action'], $this->simulation->actions(), true));
        if (!$valid) { $peer->send(['type' => 'error', 'code' => 'invalid_input']); return; }
        if ($message['sequence'] !== ($room->accepted[$actor] ?? 0) + 1) {
            $peer->send(['type' => 'error', 'code' => 'invalid_sequence', 'sequence' => $room->accepted[$actor] ?? 0]);
            return;
        }
        if (count($room->queue[$actor] ?? []) >= 4) {
            $peer->send(['type' => 'error', 'code' => 'queue_full', 'sequence' => $room->accepted[$actor] ?? 0]);
            return;
        }
        $scale = max(1.0, hypot($axes['x'], $axes['z']));
        $input = ['sequence' => $message['sequence'], 'axes' => ['x' => $axes['x'] / $scale, 'z' => $axes['z'] / $scale]];
        if (isset($message['action'])) $input['action'] = $message['action'];
        $room->queue[$actor][] = $input;
        $room->accepted[$actor] = $message['sequence'];
        $peer->send(['type' => 'ack', 'epoch' => $room->epoch, 'sequence' => $message['sequence']]);
    }

    private function axis(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && abs($value) <= 1;
    }

    public function tick(): void
    {
        foreach ($this->active as $room) {
            try { $this->advance($room); }
            catch (LostLease) { $this->loseRoom($room->id); }
        }
    }

    private function advance(ActiveRoom $room): void
    {
        $this->rooms->assertLease($room->id, $this->worker, $room->epoch);
        $members = $this->rooms->members($room->id);
        if ($members !== $room->members) {
            $room->members = $members;
            $room->history = [];
        }
        $peers = [];
        foreach ($this->peers as $connection) {
            if ($connection['room'] !== $room->id) continue;
            if (!in_array($connection['actor'], $members, true)) $this->reject($connection['peer'], 'access_denied', 1008);
            else $peers[] = $connection;
        }
        $room->queue = array_intersect_key($room->queue, array_fill_keys($members, true));
        $inputs = [];
        foreach ($members as $actor) {
            if (empty($room->queue[$actor])) continue;
            $inputs[$actor] = array_shift($room->queue[$actor]);
            $room->applied[$actor] = $inputs[$actor]['sequence'];
        }
        $room->state = $this->simulation->step($room->state, $members, $inputs, 1 / $this->tickHz);
        ++$room->tick;
        $room->idleTicks = $peers ? 0 : $room->idleTicks + 1;
        $release = $room->idleTicks >= $this->tickHz * 5;
        $result = $this->simulation->result($room->state);
        if ($result !== null) {
            $result = $this->rooms->finalize($room->id, $this->worker, $room->epoch, $room->matchId, $room->checkpoint(finished: true), $result);
            $room->durableTick = $room->tick;
        } elseif ($release || $room->tick % $this->checkpointEvery === 0) {
            $this->rooms->checkpoint($room->id, $this->worker, $room->epoch, $room->checkpoint(), $release);
            $room->durableTick = $room->tick;
        } elseif ($room->tick % max(1, intdiv($this->tickHz, 2)) === 0) {
            $this->rooms->renew($room->id, $this->worker, $room->epoch);
        }
        if ($release || $result !== null) unset($this->active[$room->id]);
        if ($release && $result === null) return;
        if ($result === null && $room->tick % $this->snapshotEvery !== 0) return;
        $frames = [];
        foreach ($members as $actor) $frames[$actor] = $this->snapshot($room, $actor);
        $room->history[] = $frames;
        if (count($room->history) > $this->historyLimit) array_shift($room->history);
        foreach ($peers as $connection) {
            $peer = $connection['peer'];
            $actor = $connection['actor'];
            if (!$this->publish($peer, $room, $actor, $frames[$actor], $result !== null)) continue;
            if ($result !== null) $this->deliverResult($peer, $room, $actor, ['roomId' => $room->id, 'matchId' => $room->matchId, 'result' => $result]);
        }
    }

    private function snapshot(ActiveRoom $room, string $actor): array
    {
        return ['type' => 'snapshot', 'roomId' => $room->id, 'epoch' => $room->epoch, 'tick' => $room->tick,
            'sequence' => $room->applied[$actor] ?? 0, 'durableTick' => $room->durableTick, 'state' => $this->simulation->view($room->state, $actor, $room->members)];
    }

    private function resume(Peer $peer, ActiveRoom $room, string $actor, mixed $cursor, bool $finished): void
    {
        $members = $this->rooms->members($room->id);
        if (!in_array($actor, $members, true)) throw new HttpException(403, 'Access denied.');
        if ($members !== $room->members) {
            $room->members = $members;
            $room->history = [];
        }
        $replay = [];
        $found = false;
        if (is_array($cursor) && ($cursor['roomId'] ?? null) === $room->id && ($cursor['epoch'] ?? null) === $room->epoch
            && is_int($cursor['tick'] ?? null)) {
            foreach ($room->history as $frames) {
                if (!isset($frames[$actor])) continue;
                $frame = $frames[$actor];
                if ($found) $replay[] = $frame;
                if ($frame['tick'] === $cursor['tick']) $found = true;
            }
        }
        if (!$replay || end($replay)['tick'] !== $room->tick) $replay[] = $this->snapshot($room, $actor);
        foreach ($replay as $frame) if (!$this->publish($peer, $room, $actor, $frame, $finished)) return;
    }

    private function publish(Peer $peer, ActiveRoom $room, string $actor, array $frame, bool $finished): bool
    {
        if (!isset($this->peers[spl_object_id($peer)])) return false;
        if (!$this->rooms->authorized($actor, $room->id)) {
            $this->reject($peer, 'access_denied', 1008);
            return false;
        }
        if (!$finished) $this->rooms->assertLease($room->id, $this->worker, $room->epoch);
        $peer->send($frame);
        return true;
    }

    private function deliverResult(Peer $peer, ActiveRoom $room, string $actor, array $receipt): void
    {
        if (!$this->publish($peer, $room, $actor, ['type' => 'result'] + $receipt, true)) return;
        $this->detach($peer);
        $peer->close(1000, 'Match finished.');
    }

    private function loseRoom(string $id): void
    {
        unset($this->active[$id]);
        foreach ($this->peers as $connection) if ($connection['room'] === $id) $this->reject($connection['peer'], 'lease_lost', 1013);
    }

    private function reject(Peer $peer, string $code, int $close): void
    {
        $this->detach($peer);
        $peer->send(['type' => 'error', 'code' => $code]);
        $peer->close($close, $code);
    }
}
