"""Check the physical game authority, optional transport and browser package consumers."""
import argparse
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

from package import ROOT, archives, build, install_php, npm_archives, read_json, run, write_json


EXAMPLE = ROOT / 'examples/live-game'
CORE = {'core', 'database', 'security', 'realtime', 'game-server'}


def copy_example(tmp):
    app = tmp / 'arena'
    shutil.copytree(EXAMPLE, app, ignore=shutil.ignore_patterns('vendor', 'node_modules', 'var', 'build', '.env',
                                                               '*.log', 'composer.lock', 'package-lock.json'))
    return app


def php_checks(tmp, dist, env, core_only):
    releases = archives(dist)
    app = tmp / 'authority'
    app.mkdir()
    manifest = dict(name='test/authority', require={'yellow-goose/game-server': '^0.2'})
    assert install_php(app, manifest, releases, env) == CORE
    run('php', '-r', r'''
        require 'vendor/autoload.php';
        if (!class_exists(ZoltaGaska\GameServer\RoomRuntime::class)
            || !class_exists(ZoltaGaska\Realtime\Tickets::class)
            || class_exists(ZoltaGaska\Realtime\OpenSwoole\WebSocketHost::class)) exit(1);
    ''', cwd=app, env=env)
    print('PASS: independent Composer authority without the optional transport or UI', flush=True)
    if core_only:
        return

    adapter = tmp / 'websocket'
    adapter.mkdir()
    manifest = dict(name='test/socket', require={'yellow-goose/realtime-openswoole': '^0.2'})
    assert install_php(adapter, manifest, releases, env) == CORE - {'game-server'} | {'realtime-openswoole'}
    run('php', '-r', r'''
        require 'vendor/autoload.php';
        if (!extension_loaded('openswoole') || !class_exists(ZoltaGaska\Realtime\OpenSwoole\WebSocketHost::class)) exit(1);
    ''', cwd=adapter, env=env)
    print('PASS: independent OpenSwoole transport with its own Composer dependencies', flush=True)
    example = copy_example(tmp)
    installed = install_php(example, read_json(example / 'composer.json'), releases, env)
    assert installed == CORE | {'realtime-openswoole', 'react-bridge', 'ssr-v8js'}, installed
    subprocess.run([sys.executable, str(ROOT / 'tests/d2-websocket.py'), '--app', str(example)], env=env, check=True)


def npm_checks(tmp, dist, env):
    app = copy_example(tmp)
    manifest = read_json(app / 'package.json')
    dependencies = manifest['dependencies'] | manifest['devDependencies']
    tarballs = npm_archives(dist, env, [name.split('/')[1] for name in dependencies if name.startswith('@yellow-goose/')])
    headless = tmp / 'headless'
    headless.mkdir()
    name = '@yellow-goose/realtime'
    write_json(headless / 'package.json', {'name': 'headless', 'private': True, 'dependencies': {name: tarballs[name]}})
    run('npm', 'install', '--offline', '--ignore-scripts', '--no-audit', '--no-fund', cwd=headless, env=env)
    assert set(read_json(headless / 'package-lock.json')['packages']) == {'', 'node_modules/' + name}
    run('node', '--input-type=module', '-e', '''
        import { createRealtimeClient } from '@yellow-goose/realtime/store';
        const store = createRealtimeClient({ roomId: 'r', actorId: 'a', matchId: 'm', websocketUrl: 'ws://localhost/ws' });
        if (store.getState().connection !== 'idle') process.exit(1);
    ''', cwd=headless, env=env)
    build(app, manifest, tarballs, env)
    assert not (app / 'node_modules').exists()
    print('PASS: framework-free realtime store tarball and detached example client/SSR build', flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--core-only', action='store_true', help='PHP baseline without OpenSwoole')
    mode.add_argument('--npm-only', action='store_true', help='Build physical npm consumers on a build host')
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix='yg-d2-consumers-') as directory:
        tmp = Path(directory)
        dist = tmp / 'dist'
        dist.mkdir()
        env = dict(os.environ, COMPOSER_DISABLE_NETWORK='1', COMPOSER_CACHE_DIR=str(tmp / 'composer-cache'))
        env.pop('NODE_PATH', None)
        if args.npm_only:
            npm_checks(tmp, dist, env)
        else:
            php_checks(tmp, dist, env, args.core_only)
