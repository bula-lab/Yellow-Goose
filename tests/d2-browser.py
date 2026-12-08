"""Two real clients, PHP websocket crash/restart, checkpoint restore and durable result."""
from pathlib import Path
import json
import os
import sqlite3
import subprocess
import time
from urllib.error import URLError
from urllib.request import urlopen
from playwright.sync_api import expect, sync_playwright
from d2_support import APP, ROOT, ArenaFixture, Session


def online(page):
    expect(page.get_by_test_id('connection')).to_have_attribute('data-state', 'online', timeout=20000)


def login(page, fixture, name):
    page.goto(fixture.base + '/login')
    page.get_by_label('Login', exact=True).fill(name)
    page.get_by_label('Password', exact=True).fill(fixture.password)
    page.get_by_role('button', name='Sign in', exact=True).click()
    expect(page.get_by_role('heading', name='Match rooms', exact=True)).to_be_visible()


def coordinate(page, actor, axis):
    return float(page.get_by_test_id('player-' + actor).get_attribute('data-' + axis))


def move_until(page, actor, key, axis, target):
    page.bring_to_front()
    online(page)
    page.keyboard.down(key)
    try:
        page.wait_for_function("([id,axis,target])=>Number(document.querySelector('[data-testid=player-'+id+']').dataset[axis])>=target",
                               arg=[actor, axis, target], timeout=10000)
    finally:
        page.keyboard.up(key)


def checks(browser, fixture):
    a = browser.new_context(viewport={'width': 1440, 'height': 980})
    b = browser.new_context(viewport={'width': 1000, 'height': 900})
    p, q = a.new_page(), b.new_page()
    errors = []
    frames = []
    def observe(socket):
        def received(value):
            try:
                packet = json.loads(value)
                frames.append({key: packet.get(key) for key in ['type', 'code', 'epoch', 'tick', 'sequence']})
            except (ValueError, TypeError):
                pass
        socket.on('framereceived', received)
    p.on('websocket', observe)
    ticket_statuses = []
    p.on('response', lambda response: ticket_statuses.append(response.status) if response.url.endswith('/api/realtime/tickets') else None)
    console_errors = []
    p.on('console', lambda message: console_errors.append(message.text) if message.type == 'error' else None)
    p.on('pageerror', lambda error: errors.append(str(error)))
    q.on('pageerror', lambda error: errors.append(str(error)))
    login(p, fixture, 'alice')
    p.get_by_test_id('create-room').click()
    try:
        online(p)
    except BaseException:
        print('Recent server frame metadata:', frames[-12:])
        print('Ticket HTTP statuses:', ticket_statuses[-10:], 'Browser errors:', console_errors[-5:])
        raise
    room_id = p.get_by_test_id('room-id').inner_text()
    url = fixture.base + '/rooms/' + room_id
    expect(p.get_by_test_id('match-status')).to_have_attribute('data-status', 'waiting')
    login(q, fixture, 'bob')
    q.get_by_label('Join a room by ID', exact=True).fill(room_id)
    q.get_by_role('button', name='Join room', exact=True).click()
    online(q)
    expect(p.get_by_test_id('player-bob')).to_be_visible()
    expect(p.get_by_test_id('match-status')).to_have_attribute('data-status', 'running')
    # Navigation preserves the exact arena frame and the websocket connection.
    arena = p.get_by_test_id('arena').element_handle()
    p.get_by_role('link', name='Players', exact=True).click()
    p.get_by_role('link', name='How to play', exact=True).click()
    expect(p.get_by_role('dialog')).to_be_visible()
    p.go_back(); expect(p.get_by_role('dialog')).to_have_count(0)
    p.go_forward(); expect(p.get_by_role('dialog')).to_be_visible()
    p.get_by_role('button', name='Zamknij', exact=True).click()
    p.get_by_role('link', name='Arena', exact=True).click()
    assert arena.evaluate("el=>el===document.querySelector('[data-testid=arena]')")
    # Sending controls moves the actor on both independent clients.
    move_until(p, 'alice', 's', 'z', 2.75)
    move_until(p, 'alice', 'd', 'x', 2.75)
    p.get_by_test_id('collect').click()
    expect(p.get_by_test_id('player-alice')).to_have_attribute('data-score', '1')
    expect(q.get_by_test_id('player-alice')).to_have_attribute('data-score', '1')
    # The checkpoint is a durable server state, not the most recent accepted input ACK.
    p.wait_for_function("Number(document.querySelector('[data-testid=durable-tick]').textContent)>0")
    time.sleep(1.2)
    epoch = int(p.get_by_test_id('epoch').inner_text())
    with sqlite3.connect(fixture.data / 'arena.sqlite') as db:
        checkpoint = json.loads(db.execute('SELECT checkpoint FROM yg_game_rooms WHERE room_id=?', [room_id]).fetchone()[0])
    assert checkpoint['state']['players']['alice']['score'] == 1
    durable_x = checkpoint['state']['players']['alice']['x']
    durable_z = checkpoint['state']['players']['alice']['z']
    fixture.stop_ws(crash=True)
    expect(p.get_by_test_id('connection')).to_have_attribute('data-state', 'reconnecting')
    fixture.start_ws()
    p.wait_for_function("old=>Number(document.querySelector('[data-testid=epoch]').textContent)>old", arg=epoch, timeout=25000)
    online(p); online(q)
    assert abs(coordinate(p, 'alice', 'x') - durable_x) < .001
    assert abs(coordinate(p, 'alice', 'z') - durable_z) < .001
    expect(p.get_by_test_id('player-alice')).to_have_attribute('data-score', '1')
    # The restored match continues and only server-side collection ends it.
    move_until(p, 'alice', 'd', 'x', 5.7)
    p.get_by_test_id('collect').click()
    expect(p.get_by_test_id('player-alice')).to_have_attribute('data-score', '2')
    move_until(p, 'alice', 'd', 'x', 8.7)
    p.get_by_test_id('collect').click()
    expect(p.get_by_test_id('connection')).to_have_attribute('data-state', 'finished')
    expect(q.get_by_test_id('connection')).to_have_attribute('data-state', 'finished')
    expect(p.get_by_role('heading', name='alice wins', exact=True)).to_be_visible()
    expect(q.get_by_role('heading', name='alice wins', exact=True)).to_be_visible()
    owner = Session(fixture).login()
    result = owner.send('/api/rooms/' + room_id + '/result')['result']
    assert result['winnerId'] == 'alice' and result['scores'] == [{'actorId': 'alice', 'score': 3}, {'actorId': 'bob', 'score': 0}]
    with sqlite3.connect(fixture.data / 'arena.sqlite') as db:
        assert db.execute('SELECT COUNT(*) FROM yg_game_results WHERE room_id=?', [room_id]).fetchone()[0] == 1
    # Reopening an ended match gives the same durable outcome and does not reconnect forever.
    p.reload()
    expect(p.get_by_test_id('connection')).to_have_attribute('data-state', 'finished', timeout=15000)
    expect(p.get_by_role('heading', name='alice wins', exact=True)).to_be_visible()
    Path(ROOT / 'test-results').mkdir(exist_ok=True)
    p.screenshot(path=str(ROOT / 'test-results/live-game-desktop.png'), full_page=True)
    p.set_viewport_size({'width': 390, 'height': 844})
    assert p.evaluate('document.documentElement.scrollWidth<=innerWidth'), 'Mobile horizontal overflow'
    p.screenshot(path=str(ROOT / 'test-results/live-game-mobile.png'), full_page=True)
    # Live membership removal clears a connected client's private room view.
    room2 = owner.send('/api/rooms', {}, 'POST', expected=201)
    charlie = Session(fixture).login('charlie')
    charlie.send('/api/rooms/' + room2['roomId'] + '/join', {}, 'POST')
    c = browser.new_context()
    c.add_cookies([{'name': key, 'value': value, 'url': fixture.base} for key, value in charlie.cookies.items()])
    r = c.new_page(); r.goto(fixture.base + '/rooms/' + room2['roomId']); online(r)
    owner.send('/api/rooms/' + room2['roomId'] + '/members/charlie', method='DELETE')
    expect(r.get_by_test_id('connection')).to_have_attribute('data-state', 'revoked', timeout=10000)
    expect(r.get_by_test_id('arena').locator('svg')).to_have_count(0)
    assert not errors, errors
    c.close(); a.close(); b.close()


def run():
    with ArenaFixture() as fixture:
        fixture.start_ws()
        with (fixture.data / 'http.log').open('w+') as log:
            server = subprocess.Popen(['php', '-S', f'127.0.0.1:{fixture.http_port}', '-t', 'public', 'public/router.php'],
                                      cwd=APP, env=fixture.env, stdout=log, stderr=log)
            try:
                for _ in range(100):
                    try:
                        urlopen(fixture.base, timeout=1).close(); break
                    except URLError:
                        time.sleep(.05)
                with sync_playwright() as pw:
                    options = {'headless': True}
                    if os.environ.get('PLAYWRIGHT_CHROMIUM_EXECUTABLE'):
                        options['executable_path'] = os.environ['PLAYWRIGHT_CHROMIUM_EXECUTABLE']
                    browser = pw.chromium.launch(**options)
                    try:
                        checks(browser, fixture)
                    finally:
                        browser.close()
            except BaseException:
                log.flush(); log.seek(0); print(log.read()[-1500:])
                fixture.ws_log.flush(); fixture.ws_log.seek(0); print(fixture.ws_log.read()[-1500:])
                raise
            finally:
                server.terminate(); server.wait(timeout=10)
    print('PASS: D2 two-client movement, persistent arena, crash/checkpoint resume, durable result and live revocation')


if __name__ == '__main__':
    run()
