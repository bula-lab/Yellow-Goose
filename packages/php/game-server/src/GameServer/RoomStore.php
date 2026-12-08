<?php
namespace ZoltaGaska\GameServer;

use Closure;
use PDO;
use PDOStatement;
use ZoltaGaska\Http\HttpException;

final class RoomStore
{
    private Closure $eligible;
    private ?Closure $clock;
    private bool $mysql;

    /** The identity lookup must read current account/role eligibility, including for connected players. */
    public function __construct(private PDO $db, callable $eligible, private int $capacity = 2, private int $leaseSeconds = 5, ?callable $clock = null)
    {
        if ($capacity < 1 || $capacity > 8 || $leaseSeconds < 2 || $leaseSeconds > 60) {
            throw new \InvalidArgumentException('Invalid room capacity or lease duration.');
        }
        $this->eligible = Closure::fromCallable($eligible);
        $this->clock = $clock === null ? null : Closure::fromCallable($clock);
        $this->mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function create(string $actor): array
    {
        $this->requireEligible($actor);
        $room = bin2hex(random_bytes(16));
        return $this->transaction(function () use ($actor, $room) {
            $this->query("INSERT INTO yg_game_rooms(room_id,match_id,owner_id,capacity,status) VALUES(?,?,?,?,'active')",
                [$room, bin2hex(random_bytes(16)), $actor, $this->capacity]);
            $this->query('INSERT INTO yg_game_members(room_id,actor_id,active) VALUES(?,?,1)', [$room, $actor]);
            return $this->describe($actor, $room);
        });
    }

    public function join(string $actor, string $room): array
    {
        $this->requireEligible($actor);
        return $this->transaction(function () use ($actor, $room) {
            $row = $this->lockRoom($room);
            $active = $this->query('SELECT active FROM yg_game_members WHERE room_id=? AND actor_id=?', [$room, $actor])->fetchColumn();
            if ($active !== false) {
                if (!(int) $active) throw new HttpException(403, 'Room access revoked.');
                return $this->describe($actor, $room);
            }
            $count = $this->query('SELECT COUNT(*) FROM yg_game_members WHERE room_id=? AND active=1', [$room])->fetchColumn();
            if ($row['status'] !== 'active' || (int) $count >= (int) $row['capacity']) throw new HttpException(409, 'Room is closed or full.');
            $this->query('INSERT INTO yg_game_members(room_id,actor_id,active) VALUES(?,?,1)', [$room, $actor]);
            return $this->describe($actor, $room);
        });
    }

    public function revoke(string $actor, string $room, string $member): array
    {
        $this->requireEligible($actor);
        return $this->transaction(function () use ($actor, $room, $member) {
            $row = $this->lockRoom($room);
            if ($row['owner_id'] !== $actor || $actor === $member) throw new HttpException(403, 'Only the owner can remove another player.');
            $this->query('UPDATE yg_game_members SET active=0 WHERE room_id=? AND actor_id=?', [$room, $member]);
            return $this->describe($actor, $room);
        });
    }

    public function authorized(string $actor, string $room): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $room) && ($this->eligible)($actor)
            && (bool) $this->query('SELECT active FROM yg_game_members WHERE room_id=? AND actor_id=?', [$room, $actor])->fetchColumn();
    }

    public function members(string $room): array
    {
        $ids = $this->query('SELECT actor_id FROM yg_game_members WHERE room_id=? AND active=1 ORDER BY actor_id', [$room])->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter($ids, $this->eligible));
    }

    public function rooms(string $actor): array
    {
        $this->requireEligible($actor);
        $ids = $this->query('SELECT room_id FROM yg_game_members WHERE actor_id=? AND active=1 ORDER BY room_id LIMIT 100', [$actor])->fetchAll(PDO::FETCH_COLUMN);
        return array_map(fn ($id) => $this->describe($actor, $id), $ids);
    }

    public function describe(string $actor, string $room): array
    {
        $this->requireAccess($actor, $room);
        $row = $this->query('SELECT room_id, match_id, owner_id, capacity, status FROM yg_game_rooms WHERE room_id=?', [$room])->fetch(PDO::FETCH_ASSOC);
        return ['roomId' => $room, 'matchId' => $row['match_id'], 'ownerId' => $row['owner_id'],
            'capacity' => (int) $row['capacity'], 'status' => $row['status'], 'members' => $this->members($room)];
    }

    public function readResult(string $actor, string $room): array
    {
        $this->requireAccess($actor, $room);
        $row = $this->query('SELECT r.match_id, f.result FROM yg_game_rooms r LEFT JOIN yg_game_results f ON f.match_id=r.match_id WHERE r.room_id=?', [$room])->fetch(PDO::FETCH_ASSOC);
        return ['roomId' => $room, 'matchId' => $row['match_id'], 'result' => $this->decode($row['result'])];
    }

    /** All authority writers lock the same row, then check the epoch, owner and database clock under that lock. */
    public function acquire(string $room, string $worker): array
    {
        return $this->transaction(function () use ($room, $worker) {
            $row = $this->lockRoom($room);
            $now = $this->now();
            if ($row['status'] === 'finished') {
                return ['epoch' => (int) $row['epoch'], 'matchId' => $row['match_id'], 'checkpoint' => $this->decode($row['checkpoint']), 'finished' => true];
            }
            if ((int) $row['lease_until'] > $now) throw new LostLease('Room is owned by another authority.');
            $epoch = (int) $row['epoch'] + 1;
            $this->query('UPDATE yg_game_rooms SET epoch=?, lease_owner=?, lease_until=? WHERE room_id=?',
                [$epoch, $worker, $now + $this->leaseSeconds, $room]);
            return ['epoch' => $epoch, 'matchId' => $row['match_id'], 'checkpoint' => $this->decode($row['checkpoint']), 'finished' => false];
        });
    }

    public function assertLease(string $room, string $worker, int $epoch): void
    {
        $row = $this->query('SELECT epoch,lease_owner,lease_until,status FROM yg_game_rooms WHERE room_id=?', [$room])->fetch(PDO::FETCH_ASSOC);
        $this->fence($row, $worker, $epoch, $this->now());
    }

    public function renew(string $room, string $worker, int $epoch): void
    {
        $this->transaction(function () use ($room, $worker, $epoch) {
            $row = $this->lockRoom($room);
            $now = $this->now();
            $this->fence($row, $worker, $epoch, $now);
            $this->query('UPDATE yg_game_rooms SET lease_until=? WHERE room_id=?', [$now + $this->leaseSeconds, $room]);
        });
    }

    public function checkpoint(string $room, string $worker, int $epoch, array $checkpoint, bool $release = false): void
    {
        $this->transaction(function () use ($room, $worker, $epoch, $checkpoint, $release) {
            $row = $this->lockRoom($room);
            $now = $this->now();
            $this->fence($row, $worker, $epoch, $now);
            $this->query('UPDATE yg_game_rooms SET checkpoint=?,lease_owner=?,lease_until=? WHERE room_id=?',
                [json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $release ? null : $worker, $release ? 0 : $now + $this->leaseSeconds, $room]);
        });
    }

    public function finalize(string $room, string $worker, int $epoch, string $match, array $checkpoint, array $result): array
    {
        return $this->transaction(function () use ($room, $worker, $epoch, $match, $checkpoint, $result) {
            $row = $this->lockRoom($room);
            if ($row['match_id'] !== $match || (int) $row['epoch'] !== $epoch || $row['lease_owner'] !== $worker) {
                throw new LostLease('Invalid match authority.');
            }
            if ($row['status'] === 'finished') {
                return $this->decode($this->query('SELECT result FROM yg_game_results WHERE match_id=?', [$match])->fetchColumn());
            }
            $this->fence($row, $worker, $epoch, $this->now());
            $this->query('INSERT INTO yg_game_results(match_id,room_id,epoch,result) VALUES(?,?,?,?)',
                [$match, $room, $epoch, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
            $this->query("UPDATE yg_game_rooms SET checkpoint=?,status='finished',lease_until=0 WHERE room_id=?",
                [json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $room]);
            return $result;
        });
    }

    private function requireEligible(string $actor): void
    {
        if ($actor === '' || strlen($actor) > 128 || !($this->eligible)($actor)) throw new HttpException(403, 'Player access required.');
    }

    private function requireAccess(string $actor, string $room): void
    {
        if (!$this->authorized($actor, $room)) throw new HttpException(403, 'Room access denied.');
    }

    private function lockRoom(string $room): array
    {
        // SQLite's first write acquires the writer lock before reading; MySQL locks just this room.
        if (!$this->mysql) $this->query('UPDATE yg_game_rooms SET epoch=epoch WHERE room_id=?', [$room]);
        $sql = 'SELECT * FROM yg_game_rooms WHERE room_id=?' . ($this->mysql ? ' FOR UPDATE' : '');
        return $this->query($sql, [$room])->fetch(PDO::FETCH_ASSOC) ?: throw new HttpException(404, 'Room not found.');
    }

    private function fence(array|false $row, string $worker, int $epoch, int $now): void
    {
        if (!$row || $row['status'] !== 'active' || (int) $row['epoch'] !== $epoch || $row['lease_owner'] !== $worker || (int) $row['lease_until'] <= $now) {
            throw new LostLease('Room lease expired or superseded.');
        }
    }

    private function now(): int
    {
        if ($this->clock !== null) return ($this->clock)();
        return (int) $this->db->query($this->mysql ? 'SELECT UNIX_TIMESTAMP()' : "SELECT strftime('%s','now')")->fetchColumn();
    }

    private function transaction(callable $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);
        return $query;
    }

    private function decode(?string $json): ?array
    {
        return $json === null ? null : json_decode($json, true, 128, JSON_THROW_ON_ERROR);
    }
}
