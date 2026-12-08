"""Exercise the example's supervised process on loopback with a real WebSocket client."""
import argparse
from contextlib import contextmanager
import json
import os
from pathlib import Path
import secrets
import signal
import socket
import sqlite3
import subprocess
import tempfile
import time

from websockets.exceptions import ConnectionClosed, InvalidStatus
from websockets.sync.client import connect


ORIGIN = 'http://127.0.0.1:8084'
EXAMPLE = Path(__file__).resolve().parents[1] / 'examples/live-game'


def available_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


@contextmanager
def authority(app, env, port, secrets_issued):
    with tempfile.TemporaryFile(mode='w+') as log:
        completed = False
        proc = subprocess.Popen(['php', 'console.php', 'serve:ws'], cwd=app, env=env,
                                start_new_session=True, stdout=log, stderr=log)
        try:
            for _ in range(100):
                if proc.poll() is not None:
                    raise RuntimeError('WebSocket process exited at startup.')
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=.2):
                        break
                except OSError:
                    time.sleep(.05)
            else:
                raise TimeoutError('WebSocket listener startup')
            yield
            completed = True
        finally:
            if proc.poll() is None:
                os.killpg(proc.pid, signal.SIGTERM)
            proc.wait(timeout=5)
            log.seek(0)
            output = log.read()
            assert all(secret not in output for secret in secrets_issued), 'Ticket leaked in worker log'
            assert 'PHP Fatal error' not in output and 'PHP Warning' not in output, output
            if completed:
                assert output.count('will reopen its authority') == 1, 'Expected one authority recovery'
            elif output:
                print(output, flush=True)


def receive(ws, kind, timeout=2):
    deadline = time.monotonic() + timeout
    while True:
        packet = json.loads(ws.recv(timeout=max(.01, deadline - time.monotonic())))
        if packet['type'] == kind:
            return packet
        if time.monotonic() >= deadline:
            raise TimeoutError(kind)


def closed(ws, expected, timeout=2):
    deadline = time.monotonic() + timeout
    try:
        while time.monotonic() < deadline:
            ws.recv(timeout=max(.01, deadline - time.monotonic()))
    except ConnectionClosed as error:
        assert error.rcvd and error.rcvd.code == expected, (error, expected)
        return
    raise AssertionError('Expected WebSocket close')


def check(app):
    port = available_port()
    url = f'ws://127.0.0.1:{port}/ws'
    with tempfile.TemporaryDirectory(prefix='yg-d2-socket-') as directory:
        env = dict(os.environ, LIVE_DATA_DIR=directory, LIVE_ORIGINS=ORIGIN, LIVE_WS_HOST='127.0.0.1',
                   LIVE_WS_PORT=str(port), LIVE_WS_URL=url, LIVE_PLAYER_PASSWORD=secrets.token_hex(18))
        for cmd in ('migrate', 'seed'):
            subprocess.run(['php', 'console.php', cmd], cwd=app, env=env, check=True, stdout=subprocess.DEVNULL)

        def application(code, *args):
            source = '$site = require "bootstrap.php"; echo json_encode(' + code + ', JSON_THROW_ON_ERROR);'
            result = subprocess.run(['php', '-r', source, '--', *args], cwd=app, env=env, check=True,
                                    capture_output=True, text=True)
            return json.loads(result.stdout)

        room = application('$site->rooms->create("alice")')["roomId"]
        other = application('$site->rooms->create("charlie")')["roomId"]
        application('$site->rooms->join("bob",$argv[1])', room)

        secrets_issued = []

        def ticket(actor='alice', room_id=room):
            secret = application('$site->tickets->issue($argv[1],$argv[2],$argv[3])', actor, room_id, ORIGIN)['ticket']
            secrets_issued.append(secret)
            return secret

        def auth(ws, secret, room_id=room):
            assert receive(ws, 'hello')['version'] == 1
            ws.send(json.dumps(dict(type='auth', version=1, roomId=room_id, ticket=secret)))

        def connection():
            return connect(url, origin=ORIGIN, open_timeout=2, close_timeout=1)

        with authority(app, env, port, secrets_issued):
            for origin, suffix, status in [(None, '', 403), ('http://other.test', '', 403), (ORIGIN, '?x=1', 404)]:
                try:
                    with connect(url + suffix, origin=origin):
                        raise AssertionError('Unexpected upgrade')
                except InvalidStatus as error:
                    assert error.response.status_code == status
            with connection() as ws:
                assert receive(ws, 'hello')['type'] == 'hello'
                closed(ws, 1008, timeout=4)
            for data, code in [('[', 1007), ('[]', 1008), (b'binary', 1003), (' ' * 2049, 1009),
                               ('{"type":"input"}', 1008)]:
                with connection() as ws:
                    receive(ws, 'hello')
                    ws.send(data)
                    closed(ws, code)
            print('PASS: exact Origin, path, auth deadline, frame format and size', flush=True)

            single = ticket()
            with connection() as ws:
                auth(ws, single, other)
                closed(ws, 1008)
            with connection() as first, connection() as second, connection() as outsider:
                auth(first, single)
                assert receive(first, 'authenticated')['actorId'] == 'alice'
                with connection() as replay:
                    auth(replay, single)
                    closed(replay, 1008)
                auth(second, ticket())
                assert receive(second, 'authenticated')['actorId'] == 'alice'
                closed(first, 1008)
                assert receive(second, 'snapshot')['roomId'] == room
                auth(outsider, ticket('charlie', other), other)
                assert receive(outsider, 'snapshot')['roomId'] == other
                with connection() as bob:
                    auth(bob, ticket('bob'))
                    assert receive(bob, 'authenticated')['actorId'] == 'bob'
                    forged = dict(type='input', sequence=1, axes=dict(x=0, z=0), score=900, position=[1, 2])
                    bob.send(json.dumps(forged))
                    assert receive(bob, 'error')['code'] == 'invalid_input'
                    valid = dict(type='input', sequence=1, axes=dict(x=1, z=0))
                    bob.send(json.dumps(valid))
                    assert receive(bob, 'ack')['sequence'] == 1
                    bob.send(json.dumps(valid))
                    assert receive(bob, 'error')['code'] == 'invalid_sequence'
                    application('$site->rooms->revoke("alice",$argv[1],"bob")', room)
                    closed(bob, 1008, 1.5)
                assert receive(second, 'snapshot')['roomId'] == room
                with sqlite3.connect(Path(directory) / 'arena.sqlite') as db:
                    db.execute('UPDATE arena_accounts SET enabled=0 WHERE id=?', ('charlie',))
                closed(outsider, 1008, 1.5)
                for _ in range(64):
                    try:
                        second.send('{"type":"noop"}')
                    except ConnectionClosed:
                        break
                closed(second, 1008)
            with connection() as ws:
                auth(ws, ticket())
                assert receive(ws, 'snapshot')['roomId'] == room
                assert ws.ping(b'alive').wait(1)
            print('PASS: single-use tickets, room isolation, replacement, input validation, revocation, rate limit, reconnect and ping', flush=True)

            # Replace the fixture database. Connection recovery must open the replacement file.
            data = Path(directory) / 'arena.sqlite'
            replacement = Path(directory) / 'restored.sqlite'
            new_room = application('$site->rooms->create("alice")')['roomId']
            secret = ticket('alice', new_room)
            with connection() as ws:
                auth(ws, ticket())
                receive(ws, 'snapshot')
                with sqlite3.connect(data) as original, sqlite3.connect(replacement) as restored:
                    original.backup(restored)
                    original.execute('ALTER TABLE yg_game_members RENAME TO unavailable_members')
                os.replace(replacement, data)
                closed(ws, 1011)
            deadline = time.monotonic() + 3
            while True:
                try:
                    ws = connection()
                    break
                except InvalidStatus as error:
                    if error.response.status_code != 503 or time.monotonic() >= deadline:
                        raise
                    time.sleep(.1)
            with ws:
                auth(ws, secret, new_room)
                assert receive(ws, 'snapshot')['roomId'] == new_room
            print('PASS: authority failure closes old peers and reopens the replacement database', flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--app', type=Path, default=EXAMPLE)
    check(parser.parse_args().app.resolve())
