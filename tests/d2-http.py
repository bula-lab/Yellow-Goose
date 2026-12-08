"""Actual HTTP authorization, CSRF, tickets and SSR for the live-game application."""
import argparse
import sqlite3
from d2_support import APP, ArenaFixture, Session


def run(ssr):
    with ArenaFixture(ssr) as fixture:
        alice, bob, charlie, guest = Session(fixture).login(), Session(fixture).login('bob'), Session(fixture).login('charlie'), Session(fixture)
        guest.send('/api/rooms', expected=401)
        alice.send('/api/rooms', {}, 'POST', expected=403, headers={'X-CSRF-Token': 'wrong'})
        room = alice.send('/api/rooms', {}, 'POST', expected=201)
        path = '/api/rooms/' + room['roomId']
        charlie.send(path, expected=403)
        bob.send(path + '/join', {}, 'POST')
        charlie.send(path + '/join', {}, 'POST', expected=409)
        ticket_path = '/api/realtime/tickets'
        alice.send(ticket_path, {'roomId': room['roomId']}, 'POST', expected=403, headers={'Origin': 'https://other.invalid'})
        ticket = alice.send(ticket_path, {'roomId': room['roomId']}, 'POST', expected=201, headers={'Origin': fixture.base})
        assert isinstance(ticket['ticket'], str) and len(ticket['ticket']) >= 32
        nav = alice.send('/rooms/' + room['roomId'], headers={'X-YG-Navigation': '1'})
        assert nav['props']['identityId'] == 'alice' and nav['props']['websocketUrl'].endswith('/ws')
        assert 'ticket' not in nav['props']
        html = alice.send('/rooms/' + room['roomId'], raw=True)
        if ssr:
            assert b'data-render-mode="ssr"' in html and b'Crystal relay' in html and b'Waiting for the arena' in html
            assert ticket['ticket'].encode() not in html
        assert alice.send(path + '/result')['result'] is None
        alice.send(path + '/members/bob', method='DELETE')
        bob.send(path, expected=403)
        bob.send(ticket_path, {'roomId': room['roomId']}, 'POST', expected=403, headers={'Origin': fixture.base})
        with sqlite3.connect(fixture.data / 'arena.sqlite') as db:
            db.execute("UPDATE arena_accounts SET enabled=0 WHERE id='alice'")
        alice.send(path, expected=401)
        alice.send(ticket_path, {'roomId': room['roomId']}, 'POST', expected=401, headers={'Origin': fixture.base})
    print('PASS: D2 CGI sessions, CSRF, capacity, room scope, origin-bound tickets, revocation and SSR')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--no-ssr', action='store_true')
    run(not parser.parse_args().no_ssr)
