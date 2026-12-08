<?php
namespace ZoltaGaska\Realtime;

use Closure;
use PDO;
use ZoltaGaska\Http\HttpException;

final class Tickets
{
    private Closure $authorize;
    private Closure $clock;

    /** authorize(actorId, roomId) resolves the current identity and room access. */
    public function __construct(private PDO $db, private array $origins, callable $authorize, private int $ttl = 30, ?callable $clock = null)
    {
        if (!$origins || $ttl < 1 || $ttl > 60) throw new \InvalidArgumentException('Invalid ticket configuration.');
        foreach ($origins as $origin) {
            if (!is_string($origin) || strlen($origin) > 255 || !preg_match('~^https?://(?:[a-z0-9.\-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?$~iD', $origin)) {
                throw new \InvalidArgumentException('Expected an exact HTTP origin.');
            }
        }
        $this->authorize = Closure::fromCallable($authorize);
        $this->clock = Closure::fromCallable($clock ?? 'time');
    }

    public function issue(string $actorId, string $roomId, string $origin): array
    {
        if (!in_array($origin, $this->origins, true) || !($this->authorize)($actorId, $roomId)) throw $this->denied();
        $now = ($this->clock)();
        $this->db->prepare('DELETE FROM yg_realtime_tickets WHERE expires_at <= ?')->execute([$now]);
        $secret = bin2hex(random_bytes(32));
        $expires = $now + $this->ttl;
        $this->db->prepare('INSERT INTO yg_realtime_tickets(digest,actor_id,room_id,origin,expires_at) VALUES(?,?,?,?,?)')
            ->execute([hash('sha256', $secret), $actorId, $roomId, $origin, $expires]);
        return ['ticket' => $secret, 'expiresAt' => $expires];
    }

    public function consume(string $secret, string $roomId, string $origin): string
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $secret) || !in_array($origin, $this->origins, true)) throw $this->denied();
        $digest = hash('sha256', $secret);
        $where = 'digest=? AND room_id=? AND origin=? AND expires_at>?';
        $args = [$digest, $roomId, $origin, ($this->clock)()];
        $read = $this->db->prepare("SELECT actor_id FROM yg_realtime_tickets WHERE $where");
        $read->execute($args);
        $actor = $read->fetchColumn();
        $read->closeCursor();
        if ($actor === false) throw $this->denied();
        $args[3] = ($this->clock)();
        $use = $this->db->prepare("DELETE FROM yg_realtime_tickets WHERE $where");
        $use->execute($args);
        if ($use->rowCount() !== 1 || !($this->authorize)($actor, $roomId)) throw $this->denied();
        return $actor;
    }

    private function denied(): HttpException { return new HttpException(403, 'Realtime access denied.'); }
}
