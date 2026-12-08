<?php
namespace Arena;

use ZoltaGaska\GameServer\Simulation;

final class ArenaSimulation implements Simulation
{
    public function actions(): array { return ['collect']; }

    public function initialState(array $members): array
    {
        $players = [];
        foreach ($members as $index => $id) $players[$id] = ['actorId' => $id, 'x' => 1.0 + 2 * $index, 'z' => 1.0, 'score' => 0];
        return ['players' => $players, 'coins' => [['id' => 'coin-1', 'x' => 3.0, 'z' => 3.0],
            ['id' => 'coin-2', 'x' => 6.0, 'z' => 3.0], ['id' => 'coin-3', 'x' => 9.0, 'z' => 3.0]],
            'obstacles' => [['x' => 5.0, 'z' => 4.0, 'width' => 2.0, 'depth' => 1.0]],
            'bounds' => ['width' => 12, 'depth' => 8], 'status' => count($members) >= 2 ? 'running' : 'waiting', 'remainingTicks' => 1200, 'winnerId' => null];
    }

    public function step(array $state, array $members, array $inputs, float $dt): array
    {
        $state['players'] = array_intersect_key($state['players'], array_fill_keys($members, true));
        foreach ($members as $index => $id) $state['players'][$id] ??= ['actorId' => $id, 'x' => 1.0 + 2 * $index, 'z' => 1.0, 'score' => 0];
        if ($state['status'] === 'finished') return $state;
        if ($state['status'] === 'waiting') {
            if (count($members) < 2) return $state;
            $state['players'] = [];
            foreach ($members as $index => $id) $state['players'][$id] = ['actorId' => $id, 'x' => 1.0 + 2 * $index, 'z' => 1.0, 'score' => 0];
            $state['status'] = 'running';
        }
        $dt = max(0.0, min(0.05, $dt));
        foreach ($members as $id) {
            $input = $inputs[$id] ?? [];
            $x = (float) ($input['axes']['x'] ?? 0);
            $z = (float) ($input['axes']['z'] ?? 0);
            if (!is_finite($x) || !is_finite($z)) continue;
            $length = max(1.0, hypot($x, $z));
            $player = &$state['players'][$id];
            $nextX = max(0.25, min(11.75, $player['x'] + $x / $length * 3 * $dt));
            if (!$this->blocked($nextX, $player['z'], $state['obstacles'])) $player['x'] = $nextX;
            $nextZ = max(0.25, min(7.75, $player['z'] + $z / $length * 3 * $dt));
            if (!$this->blocked($player['x'], $nextZ, $state['obstacles'])) $player['z'] = $nextZ;
            if (($input['action'] ?? null) === 'collect') {
                foreach ($state['coins'] as $key => $coin) {
                    if (hypot($coin['x'] - $player['x'], $coin['z'] - $player['z']) <= 0.75) {
                        ++$player['score']; unset($state['coins'][$key]); break;
                    }
                }
                $state['coins'] = array_values($state['coins']);
            }
            unset($player);
        }
        --$state['remainingTicks'];
        if (!$state['coins'] || $state['remainingTicks'] <= 0) {
            $state['status'] = 'finished';
            $best = -1; $winners = [];
            foreach ($state['players'] as $player) {
                if ($player['score'] > $best) { $best = $player['score']; $winners = [$player['actorId']]; }
                elseif ($player['score'] === $best) $winners[] = $player['actorId'];
            }
            $state['winnerId'] = count($winners) === 1 ? $winners[0] : null;
        }
        return $state;
    }

    private function blocked(float $x, float $z, array $obstacles): bool
    {
        foreach ($obstacles as $wall) {
            if (abs($x - $wall['x']) < $wall['width'] / 2 + 0.25 && abs($z - $wall['z']) < $wall['depth'] / 2 + 0.25) return true;
        }
        return false;
    }

    public function view(array $state, string $actorId, array $members): array
    {
        $state['players'] = array_values(array_intersect_key($state['players'], array_fill_keys($members, true)));
        return $state;
    }

    public function result(array $state): ?array
    {
        if ($state['status'] !== 'finished') return null;
        return ['scores' => array_values(array_map(static fn ($player) => ['actorId' => $player['actorId'], 'score' => $player['score']], $state['players'])),
            'winnerId' => $state['winnerId'], 'reason' => $state['coins'] ? 'timeout' : 'collected'];
    }
}
