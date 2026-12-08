<?php
namespace ZoltaGaska\Realtime\OpenSwoole;

use OpenSwoole\Timer;
use OpenSwoole\WebSocket\CloseFrame;
use OpenSwoole\WebSocket\Server;
use ZoltaGaska\Realtime\Peer;

final class SocketPeer implements Peer
{
    public const QUEUE_BYTES = 65536;
    private const BURST = 12;
    private const RATE = 40;
    private float $tokens = self::BURST;
    private int $lastRefill;
    private int $authDeadline;
    private bool $authenticated = false;
    private bool $closed = false;

    public function __construct(private Server $server, private int $fd)
    {
        $this->lastRefill = hrtime(true);
        $this->authDeadline = $this->lastRefill + 3_000_000_000;
    }

    public function acceptFrame(): bool
    {
        $now = hrtime(true);
        $this->checkDeadline($now);
        if ($this->closed) return false;
        $this->tokens = min(self::BURST, $this->tokens + ($now - $this->lastRefill) * self::RATE / 1e9);
        $this->lastRefill = $now;
        if ($this->tokens < 1) {
            $this->close(1008, 'Too many messages');
            return false;
        }
        $this->tokens--;
        return true;
    }

    public function checkDeadline(int $now): void
    {
        if (!$this->authenticated && $now >= $this->authDeadline) $this->close(1008, 'Authentication timeout');
    }

    public function send(array $message): void
    {
        if ($this->closed) return;
        $payload = json_encode($message, JSON_THROW_ON_ERROR);
        if ($this->push($payload, Server::WEBSOCKET_OPCODE_TEXT) && ($message['type'] ?? null) === 'authenticated') {
            $this->authenticated = true;
        }
    }

    public function push(string $payload, int $opcode): bool
    {
        if ($this->closed) return false;
        $length = strlen($payload) + 10;
        $info = $this->server->getClientInfo($this->fd);
        if (!$info || $length + $info['send_queued_bytes'] > self::QUEUE_BYTES
            || !$this->server->push($this->fd, $payload, $opcode)) {
            $this->close(1013, 'Output queue full');
            return false;
        }
        return true;
    }

    public function close(int $code, string $reason): void
    {
        if ($this->closed) return;
        $this->closed = true;
        if (!$this->server->isEstablished($this->fd)) return;
        $frame = new CloseFrame();
        $frame->code = $code;
        $frame->reason = $reason;
        // disconnect() closes TCP immediately. Unread input can reset the socket before the peer sees the close code.
        if (!$this->server->push($this->fd, $frame, Server::WEBSOCKET_OPCODE_CLOSE, 0)) {
            $this->server->close($this->fd, true);
            return;
        }
        Timer::after(1000, function (): void {
            if ($this->server->isEstablished($this->fd)) $this->server->close($this->fd, true);
        });
    }
}
