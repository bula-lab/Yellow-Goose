"""Private data, actual CGI sessions and restartable PHP websocket process for D2."""
from pathlib import Path
from email.parser import BytesParser
from http.cookies import SimpleCookie
import json
import os
import secrets
import shutil
import signal
import socket
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
APP = ROOT / 'examples/live-game'


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


class ArenaFixture:
    def __init__(self, ssr=True):
        self.tmp = tempfile.TemporaryDirectory(prefix='yg-d2-')
        self.data = Path(self.tmp.name)
        (self.data / 'sessions').mkdir()
        self.password = secrets.token_urlsafe(24)
        self.http_port, self.ws_port = free_port(), free_port()
        self.base = f'http://127.0.0.1:{self.http_port}'
        self.env = dict(os.environ, LIVE_DATA_DIR=str(self.data), GASKA_SESSION_PATH=str(self.data / 'sessions'),
                        LIVE_PLAYER_PASSWORD=self.password, LIVE_ORIGINS=self.base,
                        LIVE_WS_URL=f'ws://127.0.0.1:{self.ws_port}/ws', LIVE_WS_PORT=str(self.ws_port),
                        GASKA_SSR='1' if ssr else '0')
        self.ws = None
        self.ws_log = (self.data / 'websocket.log').open('w+')

    def cli(self, *args):
        return subprocess.check_output(['php', str(APP / 'console.php'), *args], cwd=ROOT, env=self.env, text=True)

    def start_ws(self):
        env = self.env.copy()
        configuration = json.loads(subprocess.check_output(['php', '-r', 'echo json_encode(["v8js"=>extension_loaded("v8js"),"files"=>php_ini_scanned_files()]);'], text=True, env=env))
        if configuration['v8js']:
            ini = self.data / 'websocket-ini'
            ini.mkdir(exist_ok=True)
            for value in (configuration['files'] or '').split(','):
                path = Path(value.strip())
                if path.is_file() and 'v8js' not in path.read_text().lower():
                    link = ini / path.name
                    if not link.exists():
                        link.symlink_to(path)
            env['PHP_INI_SCAN_DIR'] = str(ini)
        self.ws = subprocess.Popen(['php', str(APP / 'console.php'), 'serve:ws'], cwd=ROOT, env=env,
                                   stdout=self.ws_log, stderr=self.ws_log, start_new_session=True)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', self.ws_port), .2):
                    return
            except OSError:
                if self.ws.poll() is not None:
                    self.ws_log.flush(); self.ws_log.seek(0)
                    raise AssertionError('PHP websocket host exited: ' + self.ws_log.read()[-2000:])
                time.sleep(.05)
        raise AssertionError('PHP websocket host did not start')

    def stop_ws(self, crash=False):
        if self.ws is None:
            return
        try:
            os.killpg(self.ws.pid, signal.SIGKILL if crash else signal.SIGTERM)
        except ProcessLookupError:
            pass
        self.ws.wait(timeout=10)
        self.ws = None

    def __enter__(self):
        assert 'game-server:' in self.cli('migrate')
        assert not self.cli('migrate'), 'Repeated migrations changed the database'
        self.cli('seed')
        return self

    def __exit__(self, *_):
        self.stop_ws()
        self.ws_log.close()
        self.tmp.cleanup()


class Session:
    def __init__(self, fixture):
        self.fixture, self.cookies, self.csrf = fixture, {}, None

    def send(self, path, data=None, method='GET', expected=200, headers=None, raw=False):
        body = json.dumps(data).encode() if data is not None else b''
        env = dict(self.fixture.env, REDIRECT_STATUS='200', SCRIPT_FILENAME=str(APP / 'public/index.php'),
                   SCRIPT_NAME='/index.php', REQUEST_URI=path, REQUEST_METHOD=method, SERVER_PROTOCOL='HTTP/1.1',
                   SERVER_NAME='127.0.0.1', SERVER_PORT=str(self.fixture.http_port), GATEWAY_INTERFACE='CGI/1.1',
                   REMOTE_ADDR='127.0.0.1', HTTP_HOST=f'127.0.0.1:{self.fixture.http_port}', CONTENT_LENGTH=str(len(body)),
                   CONTENT_TYPE='application/json', HTTP_COOKIE='; '.join(f'{k}={v}' for k, v in self.cookies.items()))
        if self.csrf and method not in ('GET', 'HEAD'):
            env['HTTP_X_CSRF_TOKEN'] = self.csrf
        env.update({'HTTP_' + key.upper().replace('-', '_'): value for key, value in (headers or {}).items()})
        result = subprocess.run([shutil.which('php-cgi') or 'php-cgi'], env=env, input=body, capture_output=True, check=True)
        head, body = result.stdout.split(b'\r\n\r\n', 1)
        metadata = BytesParser().parsebytes(head)
        for value in metadata.get_all('Set-Cookie', []):
            self.cookies.update({key: morsel.value for key, morsel in SimpleCookie(value).items()})
        status = int(metadata.get('Status', '200').split()[0])
        detail = json.loads(body).get('error', 'Unexpected response') if metadata.get('Content-Type', '').startswith('application/json') else 'Non-JSON response'
        assert status == expected, f'{method} {path.split("?")[0]}: expected {expected}, got {status}: {detail}'
        assert metadata['Cache-Control'] == 'private, no-store'
        return body if raw else json.loads(body)

    def login(self, login='alice'):
        self.csrf = self.send('/api/auth/session')['csrfToken']
        self.csrf = self.send('/api/auth/login', {'login': login, 'password': self.fixture.password}, 'POST')['csrfToken']
        return self
