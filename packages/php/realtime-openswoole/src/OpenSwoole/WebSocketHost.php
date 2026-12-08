<?php
namespace ZoltaGaska\Realtime\OpenSwoole;

use Closure;
use JsonException;
use OpenSwoole\Http\Request;
use OpenSwoole\Http\Response;
use OpenSwoole\Timer;
use OpenSwoole\WebSocket\Frame;
use OpenSwoole\WebSocket\Server;
use ZoltaGaska\Realtime\WireHandler;

final class WebSocketHost
{
    private const MESSAGE_BYTES = 2048;
    private Closure $factory;
    private ?WireHandler $handler = null;
    /** @var array<int, SocketPeer> */
    private array $peers = [];
    private int $nextRetry = 0;

    /** The factory opens its own database connection after the worker starts. */
    public function __construct(private string $host, private int $port, private array $origins, callable $factory,
                                private int $tickMs = 50)
    {
        if (!$origins || $port < 1 || $port > 65535 || $tickMs < 10 || $tickMs > 100) {
            throw new \InvalidArgumentException('Invalid WebSocket host configuration.');
        }
        foreach ($origins as $origin) {
            if (!is_string($origin) || !preg_match('~^https?://(?:[a-z0-9.\-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?$~iD', $origin)) {
                throw new \InvalidArgumentException('Expected an exact HTTP origin.');
            }
        }
        $this->factory = Closure::fromCallable($factory);
    }

    public function run(): void
    {
        if (extension_loaded('v8js')) {
            throw new \RuntimeException('Start the WebSocket worker with a separate PHP CLI configuration that loads OpenSwoole and disables V8Js.');
        }
        $server = new Server($this->host, $this->port, Server::SIMPLE_MODE);
        $server->set([
            'worker_num' => 1,
            'enable_coroutine' => false,
            'max_conn' => 512,
            'package_max_length' => 8192,
            'socket_buffer_size' => SocketPeer::QUEUE_BYTES,
            'heartbeat_idle_time' => 30,
            'heartbeat_check_interval' => 5,
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
        ]);
        $server->on('WorkerStart', function (): void {
            $this->tick();
            Timer::tick($this->tickMs, fn() => $this->tick());
            Timer::tick(10000, function (): void {
                foreach ($this->peers as $peer) $peer->push('', Server::WEBSOCKET_OPCODE_PING);
            });
        });
        $server->on('Request', static function (Request $request, Response $response): void {
            $response->status(404);
            $response->end();
        });
        $server->on('Handshake', function (Request $request, Response $response) use ($server): bool {
            return $this->handshake($server, $request, $response);
        });
        $server->on('Message', function (Server $server, Frame $frame): void {
            $this->message($frame);
        });
        $server->on('Close', function (Server $server, int $fd): void {
            $peer = $this->peers[$fd] ?? null;
            unset($this->peers[$fd]);
            if ($peer) {
                try {
                    $this->handler?->detach($peer);
                } catch (\Throwable) {
                    $this->recover();
                }
            }
        });
        if (!$server->start()) throw new \RuntimeException('WebSocket server failed to start.');
    }

    private function handshake(Server $server, Request $request, Response $response): bool
    {
        $headers = $request->header;
        $origin = $headers['origin'] ?? '';
        if (!in_array($origin, $this->origins, true)) return $this->reject($response, 403);
        if (($request->server['request_uri'] ?? '') !== '/ws' || ($request->server['query_string'] ?? '') !== '') {
            return $this->reject($response, 404);
        }
        $key = $headers['sec-websocket-key'] ?? '';
        if ($request->getMethod() !== 'GET' || ($headers['sec-websocket-version'] ?? '') !== '13'
            || strtolower($headers['upgrade'] ?? '') !== 'websocket'
            || !in_array('upgrade', array_map('trim', explode(',', strtolower($headers['connection'] ?? ''))), true)
            || !preg_match('~^[a-zA-Z0-9+/]{21}[AQgw]==$~D', $key)) {
            return $this->reject($response, 400);
        }
        if (!$this->handler) return $this->reject($response, 503);
        $response->header('Upgrade', 'websocket');
        $response->header('Connection', 'Upgrade');
        $response->header('Sec-WebSocket-Accept', base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)));
        $response->status(101);
        if (!$response->end()) return false;
        $peer = $this->peers[$request->fd] = new SocketPeer($server, $request->fd);
        try {
            $this->handler->open($peer, $origin);
        } catch (\Throwable) {
            $this->recover();
        }
        return true;
    }

    private function reject(Response $response, int $status): bool
    {
        $response->status($status);
        $response->end();
        return false;
    }

    private function message(Frame $frame): void
    {
        $peer = $this->peers[$frame->fd] ?? null;
        if (!$peer || !$this->handler || !$peer->acceptFrame()) return;
        if ($frame->opcode === Server::WEBSOCKET_OPCODE_PING) {
            $peer->push($frame->data, Server::WEBSOCKET_OPCODE_PONG);
            return;
        }
        if ($frame->opcode === Server::WEBSOCKET_OPCODE_PONG) return;
        if ($frame->opcode !== Server::WEBSOCKET_OPCODE_TEXT) {
            $peer->close(1003, 'Text required');
            return;
        }
        if (strlen($frame->data) > self::MESSAGE_BYTES) {
            $peer->close(1009, 'Message too large');
            return;
        }
        try {
            $message = json_decode($frame->data, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $peer->close(1007, 'Invalid JSON');
            return;
        }
        if (!is_array($message) || array_is_list($message)) {
            $peer->close(1008, 'Object required');
            return;
        }
        try {
            $this->handler->frame($peer, $message);
        } catch (\Throwable) {
            $this->recover();
        }
    }

    private function tick(): void
    {
        $now = hrtime(true);
        if (!$this->handler && $now < $this->nextRetry) return;
        try {
            $this->handler ??= ($this->factory)();
            foreach ($this->peers as $peer) $peer->checkDeadline($now);
            $this->handler->tick();
        } catch (\Throwable) {
            $this->recover();
        }
    }

    private function recover(): void
    {
        $this->handler = null;
        $this->nextRetry = hrtime(true) + 1_000_000_000;
        foreach ($this->peers as $peer) $peer->close(1011, 'Service restarting');
        $this->peers = [];
        error_log('Realtime worker will reopen its authority connection.');
    }
}
