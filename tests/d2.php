<?php
require __DIR__ . '/../vendor/autoload.php';

use ZoltaGaska\Database\{Connection, Migrator};
use ZoltaGaska\GameServer\{GameModule, LostLease, RoomRuntime, RoomStore, Simulation};
use ZoltaGaska\Http\HttpException;
use ZoltaGaska\Module\Registry;
use ZoltaGaska\Realtime\{Peer, RealtimeModule, Tickets};
use ZoltaGaska\Security\{Identity, IdentityProvider};

final class D2Peer implements Peer
{
    public array $frames = [];
    public ?int $closed = null;
    public ?Closure $onSend = null;
    public function send(array $message): void
    {
        $this->frames[] = $message;
        if ($this->onSend !== null) ($this->onSend)($message);
    }
    public function close(int $code, string $reason): void { $this->closed = $code; }
    public function of(string $type): array { return array_values(array_filter($this->frames, fn ($m) => $m['type'] === $type)); }
    public function last(string $type): array { $frames = $this->of($type); return end($frames) ?: []; }
}

final class D2Rules implements Simulation
{
    public int $steps = 0;
    public function actions(): array { return ['finish']; }
    public function initialState(array $members): array { return ['x' => [], 'finished' => false]; }
    public function step(array $state, array $members, array $inputs, float $dt): array
    {
        ++$this->steps;
        foreach ($inputs as $actor => $input) {
            $state['x'][$actor] = ($state['x'][$actor] ?? 0) + $input['axes']['x'] * $dt * 20;
            if (($input['action'] ?? null) === 'finish') $state['finished'] = true;
        }
        return $state;
    }
    public function view(array $state, string $actorId, array $members): array
    {
        return ['privateActor' => $actorId, 'x' => $state['x'][$actorId] ?? 0, 'finished' => $state['finished']];
    }
    public function result(array $state): ?array { return $state['finished'] ? ['total' => array_sum($state['x'])] : null; }
}

function dbD2(string $target): PDO
{
    if ($target !== '--mysql') {
        $db = new PDO('sqlite:' . $target);
        $db->exec('PRAGMA foreign_keys=ON');
        $db->exec('PRAGMA busy_timeout=10000');
        return $db;
    }
    $name = getenv('MYSQL_TEST_DATABASE') ?: '';
    if (getenv('YG_INTEGRATION_MYSQL') !== '1' || !preg_match('/^[a-zA-Z0-9_]+_test$/D', $name)) {
        throw new RuntimeException('Select disposable *_test database and YG_INTEGRATION_MYSQL=1.');
    }
    return new PDO(Connection::dsn(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => getenv('MYSQL_TEST_PORT') ?: 3306,
        'database' => $name, 'charset' => 'utf8mb4']), getenv('MYSQL_TEST_USERNAME') ?: 'root', getenv('MYSQL_TEST_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function checkD2(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $what);
    ++$GLOBALS['checks'];
}

function throwsD2(string $class, callable $op, string $what): void
{
    try { $op(); } catch (Throwable $e) {
        if (!$e instanceof $class) throw $e;
        checkD2(true, $what);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $what);
}

function waitD2(callable $ready): void
{
    $deadline = microtime(true) + 10;
    while (!$ready()) {
        if (microtime(true) >= $deadline) throw new RuntimeException('Writer barrier timed out.');
        usleep(10000);
        clearstatcache();
    }
}

const D2_ORIGIN = 'https://game.test';
if (($argv[1] ?? '') === '--writer') {
    [, , $target, $prefix, $slot, $kind, $room, $value] = $argv;
    $db = dbD2($target);
    $rooms = new RoomStore($db, fn () => true);
    $tickets = new Tickets($db, [D2_ORIGIN], [$rooms, 'authorized']);
    touch($prefix . $slot);
    waitD2(fn () => is_file($prefix . 'go'));
    try {
        match ($kind) {
            'ticket' => $tickets->consume($value, $room, D2_ORIGIN),
            'lease' => $rooms->acquire($room, $value . $slot),
            'join' => $rooms->join($value . $slot, $room),
        };
        echo 'ok';
    } catch (HttpException|LostLease) { echo 'rejected'; }
    return;
}

function raceD2(string $target, string $tmp, string $kind, string $room, string $value): void
{
    $prefix = $tmp . '/' . $kind . '-';
    $jobs = [];
    try {
        foreach ([0, 1] as $slot) {
            $process = proc_open([PHP_BINARY, __FILE__, '--writer', $target, $prefix, (string) $slot, $kind, $room, $value],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) throw new RuntimeException('Cannot start test writer.');
            $jobs[] = [$process, $pipes];
        }
        waitD2(fn () => is_file($prefix . '0') && is_file($prefix . '1'));
        touch($prefix . 'go');
        $outcomes = [];
        foreach ($jobs as [$proc, $pipes]) {
            $outcomes[] = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) throw new RuntimeException($err);
        }
        sort($outcomes);
        checkD2($outcomes === ['ok', 'rejected'], "one winner for concurrent $kind");
    } finally {
        touch($prefix . 'go');
        foreach ($jobs as [$proc]) if (is_resource($proc)) proc_close($proc);
    }
}

function connectD2(RoomRuntime $runtime, Tickets $tickets, string $actor, string $room, ?array $cursor = null, ?D2Peer $peer = null): D2Peer
{
    $peer ??= new D2Peer();
    $runtime->open($peer, D2_ORIGIN);
    $message = ['type' => 'auth', 'version' => 1, 'roomId' => $room, 'ticket' => $tickets->issue($actor, $room, D2_ORIGIN)['ticket']];
    if ($cursor !== null) $message['cursor'] = $cursor;
    $runtime->frame($peer, $message);
    return $peer;
}

function inputD2(int $sequence, float $x = 1, ?string $action = null): array
{
    $input = ['type' => 'input', 'axes' => ['x' => $x, 'z' => 0], 'sequence' => $sequence];
    if ($action !== null) $input['action'] = $action;
    return $input;
}

$checks = 0;
$tmp = sys_get_temp_dir() . '/yg-d2-' . bin2hex(random_bytes(5));
mkdir($tmp, 0700);
$target = ($argv[1] ?? null) === '--mysql' ? '--mysql' : $tmp . '/rooms.sqlite';
$db = dbD2($target);
$prefix = 'd2-' . bin2hex(random_bytes(4));
$alice = $prefix . '-alice';
$bob = $prefix . '-bob';
$blocked = [];
$eligible = function ($id) use (&$blocked) { return !isset($blocked[$id]); };
$now = time();
$clock = function () use (&$now) { return $now; };
$rooms = new RoomStore($db, $eligible, 2, 5, $clock);
$tickets = new Tickets($db, [D2_ORIGIN], [$rooms, 'authorized'], 30, $clock);
$auth = new class implements IdentityProvider {
    public function identity(\ZoltaGaska\Http\Request $request): ?Identity { return null; }
};
$registry = Registry::boot([new GameModule($rooms, $auth), new RealtimeModule($tickets, $auth)]);
$trigger = 'd2_' . bin2hex(random_bytes(4));
try {
    $migrator = new Migrator($db, $tmp, $registry->migrationDirectories());
    $migrator->migrate();
    checkD2($migrator->migrate() === [], 'repeatable migrations');
    $first = $rooms->create($alice);
    $room = $first['roomId'];
    $other = $rooms->create($bob)['roomId'];
    $rooms->join($bob, $room);
    throwsD2(HttpException::class, fn () => $rooms->join('third', $room), 'room capacity');
    throwsD2(HttpException::class, fn () => $rooms->describe($alice, $other), 'read isolation');
    throwsD2(HttpException::class, fn () => $rooms->readResult($alice, $other), 'result access');
    throwsD2(HttpException::class, fn () => $tickets->issue($alice, $room, 'https://other.test'), 'issuer origin check');
    $token = $tickets->issue($alice, $room, D2_ORIGIN)['ticket'];
    throwsD2(HttpException::class, fn () => $tickets->consume($token, $other, D2_ORIGIN), 'ticket room binding');
    throwsD2(HttpException::class, fn () => $tickets->consume($token, $room, 'https://other.test'), 'consumer origin check');
    checkD2($tickets->consume($token, $room, D2_ORIGIN) === $alice, 'ticket resolves authenticated actor');
    throwsD2(HttpException::class, fn () => $tickets->consume($token, $room, D2_ORIGIN), 'ticket replay denied');
    $token = $tickets->issue($alice, $room, D2_ORIGIN)['ticket'];
    $now += 30;
    throwsD2(HttpException::class, fn () => $tickets->consume($token, $room, D2_ORIGIN), 'expiry boundary');
    $token = $tickets->issue($bob, $room, D2_ORIGIN)['ticket'];
    $blocked[$bob] = true;
    throwsD2(HttpException::class, fn () => $tickets->consume($token, $room, D2_ORIGIN), 'fresh role lookup at auth');
    unset($blocked[$bob]);
    $concurrent = $rooms->create($alice)['roomId'];
    raceD2($target, $tmp, 'join', $concurrent, $prefix);
    raceD2($target, $tmp, 'ticket', $room, $tickets->issue($alice, $room, D2_ORIGIN)['ticket']);
    raceD2($target, $tmp, 'lease', $concurrent, $prefix);

    $runtime = new RoomRuntime($tickets, $rooms, new D2Rules(), 20, 2, 4, 3);
    $a = connectD2($runtime, $tickets, $alice, $room);
    $b = connectD2($runtime, $tickets, $bob, $room);
    $epoch = $a->last('authenticated')['epoch'];
    checkD2($a->last('snapshot')['durableTick'] === null && $epoch === 1, 'initial authority');
    foreach ([inputD2(1, 2), inputD2(1) + ['score' => 10], inputD2(1, 0, 'admin'), ['type' => 'result', 'result' => 3]] as $bad) {
        $runtime->frame($a, $bad);
        checkD2($a->last('error')['code'] === 'invalid_input' && !$a->of('ack'), 'unsupported input rejected');
    }
    $runtime->frame($a, inputD2(2));
    checkD2($a->last('error')['code'] === 'invalid_sequence', 'reject skipped sequence');
    $runtime->frame($a, inputD2(1));
    $runtime->frame($a, inputD2(1));
    checkD2(count($a->of('ack')) === 1 && $a->last('error')['code'] === 'invalid_sequence', 'duplicate input cannot advance twice');
    for ($i = 0; $i < 4; ++$i) $runtime->tick();
    checkD2($a->last('snapshot')['durableTick'] === 4 && $a->last('snapshot')['sequence'] === 1 && $a->last('snapshot')['state']['x'] == 1,
        'checkpoint encloses applied sequence and authoritative simulation');
    $runtime->detach($b);
    for ($i = 0; $i < 4; ++$i) $runtime->tick();
    $b = connectD2($runtime, $tickets, $bob, $room, ['roomId' => $room, 'epoch' => $epoch, 'tick' => 4]);
    checkD2(array_column($b->of('snapshot'), 'tick') === [6, 8] && $b->last('snapshot')['state']['privateActor'] === $bob, 'retained actor-specific replay');
    $expired = connectD2($runtime, $tickets, $bob, $room, ['roomId' => $room, 'epoch' => $epoch, 'tick' => 2]);
    checkD2(array_column($expired->of('snapshot'), 'tick') === [8] && $b->last('error')['code'] === 'replaced', 'expired cursor falls back to full snapshot');
    $foreign = connectD2($runtime, $tickets, $bob, $room, ['roomId' => $other, 'epoch' => $epoch, 'tick' => 4]);
    checkD2(array_column($foreign->of('snapshot'), 'tick') === [8], 'foreign cursor cannot select replay');
    $blocked[$bob] = true;
    $runtime->tick();
    checkD2($foreign->closed === 1008 && count($foreign->of('snapshot')) === 1, 'live account revocation blocks next broadcast');
    unset($blocked[$bob]);
    $b = connectD2($runtime, $tickets, $bob, $room);
    $rooms->revoke($alice, $room, $bob);
    $runtime->frame($b, inputD2(1));
    checkD2($b->closed === 1008 && !$b->of('ack'), 'revoked member cannot submit input');
    throwsD2(HttpException::class, fn () => $rooms->join($bob, $room), 'removed player cannot self-rejoin');

    $runtime->frame($a, inputD2(2));
    $runtime->tick(); // tick 10 applied, latest durable checkpoint is tick 8.
    checkD2($a->last('snapshot')['sequence'] === 2 && $a->last('snapshot')['durableTick'] === 8, 'input acceptance is volatile');
    $reader = dbD2($target);
    $secondStore = new RoomStore($reader, $eligible, 2, 5, $clock);
    $secondTickets = new Tickets($reader, [D2_ORIGIN], [$secondStore, 'authorized'], 30, $clock);
    $next = new RoomRuntime($secondTickets, $secondStore, new D2Rules(), 20, 2, 4, 3);
    $busy = connectD2($next, $secondTickets, $alice, $room);
    checkD2($busy->closed === 1013 && !$busy->of('authenticated'), 'live lease prevents competing authority');
    $q = $db->prepare('SELECT lease_owner FROM yg_game_rooms WHERE room_id=?');
    $q->execute([$room]);
    $oldOwner = $q->fetchColumn();
    $q->closeCursor();
    $now += 5;
    $restored = connectD2($next, $secondTickets, $alice, $room, ['roomId' => $room, 'epoch' => $epoch, 'tick' => 10]);
    checkD2($restored->last('authenticated')['epoch'] === 2 && $restored->last('authenticated')['sequence'] === 1
        && $restored->last('snapshot')['tick'] === 8 && $restored->last('snapshot')['state']['x'] == 1, 'takeover resumes only durable inputs');
    $runtime->frame($a, inputD2(3));
    checkD2($a->closed === 1013 && $a->last('ack')['sequence'] === 2, 'superseded live process cannot acknowledge new input');
    foreach ([fn () => $rooms->renew($room, $oldOwner, 1), fn () => $rooms->checkpoint($room, $oldOwner, 1, []),
        fn () => $rooms->finalize($room, $oldOwner, 1, $first['matchId'], [], ['total' => 99])] as $op) {
        throwsD2(LostLease::class, $op, 'stale lease cannot change durable state');
    }

    $next->frame($restored, inputD2(2, 0, 'finish'));
    $db->exec($target === '--mysql'
        ? "CREATE TRIGGER $trigger BEFORE UPDATE ON yg_game_rooms FOR EACH ROW BEGIN IF NEW.status='finished' AND NEW.room_id='$room' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test write failure'; END IF; END"
        : "CREATE TRIGGER $trigger BEFORE UPDATE ON yg_game_rooms WHEN NEW.status='finished' AND NEW.room_id='$room' BEGIN SELECT RAISE(ABORT,'test write failure'); END");
    throwsD2(PDOException::class, fn () => $next->tick(), 'finalization propagates database failure');
    checkD2(!$restored->of('result') && $rooms->readResult($alice, $room)['result'] === null
        && $rooms->describe($alice, $room)['status'] === 'active', 'receipt and finished state roll back together');
    $db->exec("DROP TRIGGER $trigger");
    $now += 6;
    $recovered = new RoomRuntime($secondTickets, $secondStore, new D2Rules());
    $final = connectD2($recovered, $secondTickets, $alice, $room);
    checkD2($final->last('authenticated')['sequence'] === 1, 'failed finalization cannot persist volatile sequence');
    $recovered->frame($final, inputD2(2, 0, 'finish'));
    $recovered->tick();
    $result = $final->last('result');
    checkD2($result['result']['total'] == 1 && $result['matchId'] === $first['matchId'] && $final->closed === 1000
        && $final->last('snapshot')['state']['finished'] && $final->last('snapshot')['durableTick'] === 9, 'final snapshot precedes committed server result');
    $q->execute([$room]);
    $finalOwner = $q->fetchColumn();
    $q->closeCursor();
    $receipt = $rooms->finalize($room, $finalOwner, 3, $first['matchId'], [], ['total' => 400]);
    checkD2($receipt['total'] == 1 && $rooms->readResult($alice, $room)['result'] === $receipt, 'repeated finalization returns original receipt');
    $finished = connectD2($recovered, $secondTickets, $alice, $room);
    checkD2($finished->closed === 1000 && $finished->last('result') === $result && $finished->last('snapshot')['state']['finished'],
        'reconnect to finished room reads final checkpoint and receipt');

    $terminalId = $rooms->create($alice)['roomId'];
    $terminalRules = new D2Rules();
    $terminalRuntime = new RoomRuntime($tickets, $rooms, $terminalRules);
    $lastPlayer = connectD2($terminalRuntime, $tickets, $alice, $terminalId);
    $lastEpoch = $lastPlayer->last('authenticated')['epoch'];
    $terminalRuntime->frame($lastPlayer, inputD2(1, 1, 'finish'));
    $terminalRuntime->frame($lastPlayer, inputD2(2, 1));
    checkD2(array_column($lastPlayer->of('ack'), 'sequence') === [1, 2], 'both inputs accepted before the terminal tick');
    $terminalRuntime->detach($lastPlayer);
    $terminalRuntime->tick();
    checkD2(!$lastPlayer->of('result') && $terminalRules->steps === 1, 'player disconnected before receipt delivery');
    $restart = new RoomRuntime($secondTickets, $secondStore, $terminalRules);
    $terminalPeer = connectD2($restart, $secondTickets, $alice, $terminalId);
    $restart->tick();
    checkD2($terminalPeer->last('authenticated')['epoch'] === $lastEpoch && $terminalPeer->last('authenticated')['sequence'] === 2
        && $terminalPeer->last('snapshot')['sequence'] === 1, 'finished epoch preserves accepted and applied watermarks separately');
    checkD2(count($terminalPeer->of('result')) === 1 && $terminalPeer->last('result')['result']['total'] == 1
        && $terminalPeer->closed === 1000 && $terminalRules->steps === 1, 'reconnect delivers one committed result without simulating queued inputs');

    // Let a second SQL connection acquire the lease between two sends in the same broadcast or replay.
    foreach (['broadcast', 'replay'] as $delivery) {
        $deliveryId = $rooms->create($alice)['roomId'];
        $rooms->join($bob, $deliveryId);
        $publisher = new RoomRuntime($tickets, $rooms, new D2Rules());
        $firstPeer = connectD2($publisher, $tickets, $alice, $deliveryId);
        $secondPeer = connectD2($publisher, $tickets, $bob, $deliveryId);
        $takeover = function ($frame) use (&$now, $secondStore, $deliveryId) {
            if ($frame['type'] !== 'snapshot') return;
            $now += 6;
            $secondStore->acquire($deliveryId, 'next-owner');
        };
        if ($delivery === 'broadcast') {
            $firstPeer->onSend = $takeover;
            $publisher->tick();
            $publisher->tick();
            checkD2(array_column($secondPeer->of('snapshot'), 'tick') === [0] && $secondPeer->closed === 1013,
                'takeover after first broadcast recipient fences the second recipient');
        } else {
            $publisher->detach($secondPeer);
            for ($i = 0; $i < 6; ++$i) $publisher->tick();
            $resume = new D2Peer();
            $resume->onSend = $takeover;
            connectD2($publisher, $tickets, $bob, $deliveryId, ['roomId' => $deliveryId, 'epoch' => 1, 'tick' => 2], $resume);
            checkD2(array_column($resume->of('snapshot'), 'tick') === [4] && $resume->closed === 1013 && $firstPeer->closed === 1013,
                'takeover during replay suppresses the next history frame and disconnects the old authority');
        }
    }

    $leaseRoom = $rooms->create($alice)['roomId'];
    $lease = $rooms->acquire($leaseRoom, 'renew-test');
    $now += 4;
    $rooms->renew($leaseRoom, 'renew-test', $lease['epoch']);
    $now += 4;
    $rooms->assertLease($leaseRoom, 'renew-test', $lease['epoch']);
    $now++;
    throwsD2(LostLease::class, fn () => $rooms->checkpoint($leaseRoom, 'renew-test', $lease['epoch'], []), 'expired owner cannot write even before takeover');

    // A database error during authorization must propagate before the runtime adds an input or emits an ACK.
    $fault = false;
    $failStore = new RoomStore($db, function () use (&$fault) {
        if ($fault) throw new PDOException('Connection unavailable.');
        return true;
    }, 2, 5, $clock);
    $failTickets = new Tickets($db, [D2_ORIGIN], [$failStore, 'authorized'], 30, $clock);
    $fail = new RoomRuntime($failTickets, $failStore, new D2Rules());
    $p = connectD2($fail, $failTickets, $alice, $leaseRoom);
    $fault = true;
    throwsD2(PDOException::class, fn () => $fail->frame($p, inputD2(1)), 'disconnected database');
    checkD2(!$p->of('ack'), 'no acceptance after failed authorization');
    echo "D2 authority: $checks checks passed (" . $db->getAttribute(PDO::ATTR_DRIVER_NAME) . ").\n";
} finally {
    $db->exec("DROP TRIGGER IF EXISTS $trigger");
    if ($target === '--mysql') {
        foreach (['yg_realtime_tickets', 'yg_game_results', 'yg_game_members'] as $table) {
            $db->prepare("DELETE FROM $table WHERE room_id IN (SELECT room_id FROM yg_game_rooms WHERE owner_id IN (?,?))")->execute([$alice, $bob]);
        }
        $db->prepare('DELETE FROM yg_game_rooms WHERE owner_id IN (?,?)')->execute([$alice, $bob]);
    }
    foreach (glob($tmp . '/*') ?: [] as $file) unlink($file);
    rmdir($tmp);
}
