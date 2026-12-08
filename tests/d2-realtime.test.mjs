import test from 'node:test';
import assert from 'node:assert/strict';
import { createRealtimeClient } from '../packages/js/realtime/src/store.js';
import { displayPosition, validView, validResult } from '../examples/live-game/app/components/positions.js';

const roomId = 'room-a', actorId = 'alice', matchId = 'match-a', websocketUrl = 'ws://localhost:8091/arena';
const view = { status: 'running', remainingTicks: 1200, winnerId: null, bounds: { width: 12, depth: 8 },
    players: [{ actorId, x: 2, z: 2, score: 0 }], coins: [{ id: 'coin', x: 2, z: 3 }],
    obstacles: [{ x: 5, z: 4, width: 2, depth: 1 }] };
const auth = { type: 'authenticated', version: 1, roomId, actorId, matchId, epoch: 1, sequence: 0 };
const snapshot = { type: 'snapshot', roomId, epoch: 1, tick: 0, durableTick: null, sequence: 0, state: view };
const turn = () => new Promise(resolve => setImmediate(resolve));

function harness(options = {}) {
    let time = 0, timerId = 0;
    const requests = [], sockets = [], timers = new Map();
    const client = createRealtimeClient({
        roomId, actorId, matchId, websocketUrl, validateSnapshot: validView, validateResult: validResult,
        now: () => time, schedule(fn, ms) { timers.set(++timerId, { fn, ms }); return timerId; },
        cancel(id) { timers.delete(id); },
        async fetchTicket(args) { requests.push(args); return { ticket: 'ticket-' + requests.length, expiresAt: 999 }; },
        openSocket(url) {
            const socket = { url, sent: [], readyState: 1, bufferedAmount: 0, closed: false,
                close() { this.closed = true; }, send(raw) { this.sent.push(JSON.parse(raw)); },
                message(frame) { this.onmessage({ data: JSON.stringify(frame) }); } };
            sockets.push(socket);
            return socket;
        }, ...options
    });
    function fire() {
        assert.equal(timers.size, 1);
        const [id, { fn, ms }] = timers.entries().next().value;
        timers.delete(id); time += ms; fn();
        return ms;
    }
    async function start() { client.start(); await turn(); return sockets.at(-1); }
    function handshake(sock, authChanges = {}, snapshotChanges = {}) {
        sock.message({ type: 'hello', version: 1 });
        sock.message({ ...auth, ...authChanges });
        sock.message({ ...snapshot, ...snapshotChanges });
    }
    return { client, start, state: client.getState, timers, handshake, fire, requests, sockets,
        advance(ms) { time += ms; } };
}

test('construction is safe without browser globals; auth is the first outgoing frame and stays out of URLs', async () => {
    const h = harness();
    assert.equal(h.state().connection, 'idle');
    assert.equal(h.sockets.length, 0);
    assert.equal(h.client.sendInput({ x: 1, z: 0 }), false);
    const socket = await h.start();
    assert.equal(socket.url, websocketUrl);
    assert.deepEqual(socket.sent, []);
    socket.message({ type: 'hello', version: 1 });
    assert.deepEqual(socket.sent, [{ type: 'auth', version: 1, roomId, ticket: 'ticket-1' }]);
    socket.message(auth);
    assert.equal(h.state().connection, 'synchronizing');
    assert.equal(h.client.sendInput({ x: 1, z: 0 }), false);
    socket.message(snapshot);
    assert.equal(h.state().connection, 'online');
    h.client.stop();
    assert.equal(h.timers.size, 0);
    assert.equal(socket.onmessage, null);
    assert.equal(socket.closed, true);
});

test('sequence, ACK, applied input and durable checkpoint advance independently', async () => {
    const h = harness();
    const sock = await h.start(); h.handshake(sock);
    assert.ok(h.client.sendInput({ x: 1, z: 0 }, 'collect'));
    assert.deepEqual(sock.sent.at(-1), { type: 'input', sequence: 1, axes: { x: 1, z: 0 }, action: 'collect' });
    sock.message({ type: 'ack', epoch: 1, sequence: 1 });
    assert.equal(h.state().acknowledged, 1);
    assert.equal(h.state().applied, 0);
    assert.equal(h.state().pending.length, 1);
    assert.equal(h.state().durableTick, null);
    sock.message({ ...snapshot, sequence: 1, tick: 2 });
    assert.equal(h.state().applied, 1);
    assert.deepEqual(h.state().pending, []);
    assert.equal(h.state().durableTick, null);
    sock.message({ ...snapshot, sequence: 1, tick: 20, durableTick: 20 });
    assert.equal(h.state().durableTick, 20);
    sock.message({ ...snapshot, tick: 2 });
    assert.equal(h.state().tick, 20);
    assert.equal(h.state().connection, 'online');
});

test('fresh ticket and room-scoped cursor on reconnect; same epoch resumes only after a full snapshot', async () => {
    const h = harness();
    const old = await h.start(); h.handshake(old, { sequence: 10 }, { tick: 100, sequence: 9, durableTick: 100 });
    assert.ok(h.client.sendInput({ x: 1, z: 0 }));
    const late = old.onmessage;
    old.onclose();
    assert.equal(h.client.sendInput({ x: 1, z: 0 }), false);
    assert.deepEqual(h.state().pending, []);
    assert.equal(h.fire(), 250); await turn();
    const next = h.sockets.at(-1);
    next.message({ type: 'hello', version: 1 });
    assert.deepEqual(next.sent[0], { type: 'auth', version: 1, roomId, ticket: 'ticket-2', cursor: { roomId, epoch: 1, tick: 100 } });
    late({ data: JSON.stringify({ type: 'error', code: 'access_denied' }) });
    next.message({ ...auth, sequence: 10 });
    assert.equal(h.client.sendInput({ x: 0, z: 1 }), false);
    next.message({ ...snapshot, sequence: 10, tick: 106, durableTick: 100 });
    assert.equal(h.state().previous, null);
    assert.equal(next.sent.length, 1);
    assert.ok(h.client.sendInput({ x: 0, z: 1 }));
    assert.deepEqual(next.sent[1], { type: 'input', sequence: 11, axes: { x: 0, z: 1 } });
});

test('takeover permits tick/sequence rollback to durable checkpoint and drops speculative input', async () => {
    const h = harness();
    const old = await h.start(); h.handshake(old, { sequence: 50 }, { tick: 138, sequence: 50, durableTick: 120 });
    h.client.sendInput({ x: 1, z: 1 });
    old.message({ type: 'ack', epoch: 1, sequence: 51 });
    old.message({ type: 'error', code: 'lease_lost' });
    h.fire(); await turn();
    const next = h.sockets.at(-1);
    next.message({ type: 'hello', version: 1 });
    next.message({ ...auth, epoch: 2, sequence: 32 });
    assert.equal(h.state().snapshot, null);
    assert.equal(h.state().tick, null);
    assert.equal(h.state().acknowledged, 32);
    next.message({ ...snapshot, epoch: 2, tick: 120, sequence: 32, durableTick: 120 });
    assert.equal(next.sent.length, 1);
    assert.ok(h.client.sendInput({ x: -1, z: 0 }));
    assert.equal(next.sent[1].sequence, 33);
    assert.equal(h.state().durableTick, 120);
});

test('duplicate snapshots and tick gaps never interpolate over missing history', async () => {
    const h = harness();
    const sock = await h.start(); h.handshake(sock);
    sock.message({ ...snapshot, tick: 2 });
    assert.deepEqual(h.state().previous, view);
    const before = h.state();
    sock.message({ ...snapshot, tick: 2 });
    assert.equal(h.state(), before);
    sock.message({ ...snapshot, tick: 48, durableTick: 40 });
    assert.equal(h.state().previous, null);
    assert.equal(h.state().tick, 48);
});

test('bounded input cadence and backpressure drop intent without allocating later sequence numbers', async () => {
    const h = harness();
    const sock = await h.start(); h.handshake(sock);
    sock.bufferedAmount = 60000;
    assert.equal(h.client.sendInput({ x: 1, z: 1 }), false);
    assert.equal(h.state().sequence, 0);
    sock.bufferedAmount = 0;
    assert.ok(h.client.sendInput({ x: 1, z: 0 }));
    assert.equal(h.client.sendInput({ x: 1, z: 0 }), false);
    for (let i = 1; i < 8; i++) { h.advance(50); assert.ok(h.client.sendInput({ x: 1, z: 0 })); }
    h.advance(2000);
    for (let i = 0; i < 1000; i++) assert.equal(h.client.sendInput({ x: -1, z: 0 }), false);
    assert.equal(h.state().pending.length, 8);
    sock.message({ ...snapshot, sequence: 8, tick: 12 });
    assert.equal(sock.sent.length, 9);
    assert.ok(h.client.sendInput({ x: 0, z: 1 }));
    assert.equal(sock.sent.at(-1).sequence, 9);
    assert.equal(h.client.sendInput({ x: Infinity, z: 1 }), false);
    assert.equal(h.client.sendInput({ x: -2, z: 1 }), false);
});

test('malformed identity, scope, authority clocks or payload cause recovery with controls disabled', async () => {
    const cases = [
        [{ ...auth, roomId: 'foreign' }], [{ ...auth, matchId: 'foreign' }], [{ ...auth, actorId: 'foreign' }],
        [{ ...auth, epoch: -1 }], [{ ...auth, sequence: 0.5 }], [auth, { ...snapshot, epoch: 2 }],
        [auth, { ...snapshot, roomId: 'foreign' }], [auth, { ...snapshot, tick: -1 }],
        [auth, { ...snapshot, sequence: 900 }], [auth, { ...snapshot, state: { score: 10 } }],
        [auth, { ...snapshot, durableTick: 90 }], [auth, snapshot, { type: 'ack', epoch: 2, sequence: 0 }],
        [auth, snapshot, { type: 'result', roomId, matchId: 'elsewhere', result: {} }]
    ];
    for (const frames of cases) {
        const h = harness();
        const sock = await h.start(); sock.message({ type: 'hello', version: 1 });
        for (const frame of frames) sock.message(frame);
        assert.equal(h.state().connection, 'reconnecting');
        assert.equal(h.client.sendInput({ x: 1, z: 1 }), false);
        assert.equal(sock.closed, true);
    }
});

test('timeouts and repeated failures back off; stopping aborts tickets and ignores late completions', async () => {
    const h = harness(); await h.start();
    for (const ms of [250, 500, 1000, 2000, 4000, 5000, 5000]) {
        assert.equal(h.fire(), 5000);
        assert.equal(h.fire(), ms); await turn();
    }
    h.client.stop();
    assert.equal(h.timers.size, 0);
    let resolve, signal;
    const late = harness({ fetchTicket: args => { signal = args.signal; return new Promise(done => { resolve = done; }); } });
    await late.start(); late.client.stop();
    assert.equal(signal.aborted, true);
    resolve({ ticket: 'expired' }); await turn();
    assert.equal(late.sockets.length, 0);
    assert.equal(late.timers.size, 0);
});

test('revocation, replacement and denied ticket requests clear private state without auto-reconnect', async () => {
    for (const code of ['access_denied', 'replaced']) {
        const h = harness(); const sock = await h.start(); h.handshake(sock);
        sock.message({ type: 'error', code }); h.client.start();
        assert.equal(h.state().connection, 'revoked'); assert.equal(h.state().snapshot, null);
        assert.equal(h.timers.size, 0); assert.equal(h.requests.length, 1);
    }
    const h = harness({ fetchTicket: async () => { throw Object.assign(new Error(), { status: 403 }); } });
    await h.start(); assert.equal(h.state().connection, 'revoked'); assert.equal(h.sockets.length, 0);
});

test('a final scoped result closes once and uses scores exclusively from authority', async () => {
    const h = harness(); const sock = await h.start(); h.handshake(sock);
    const result = { reason: 'collected', winnerId: actorId, scores: [{ actorId, score: 3 }] };
    sock.message({ ...snapshot, tick: 40, durableTick: 40, state: { ...view, status: 'finished' } });
    sock.message({ type: 'result', matchId, roomId, result });
    assert.deepEqual(h.state().result, result);
    assert.equal(h.state().connection, 'finished');
    assert.equal(h.client.sendInput({ x: 1, z: 0 }), false);
    assert.equal(h.timers.size, 0); assert.equal(sock.closed, true);
});

test('a returning member receives the durable timeout draw even when its scoreboard is empty', async () => {
    const h = harness();
    const sock = await h.start();
    h.handshake(sock, { epoch: 2 }, { epoch: 2, tick: 1200, durableTick: 1200,
        state: { ...view, status: 'finished', players: [], remainingTicks: 0 } });
    const result = { scores: [], winnerId: null, reason: 'timeout' };
    sock.message({ type: 'result', roomId, matchId, result });
    assert.deepEqual(h.state().result, result);
    assert.equal(h.state().connection, 'finished');
    assert.equal(sock.closed, true);
    h.client.start();
    assert.equal(h.timers.size, 0);
    assert.equal(h.requests.length, 1);
    assert.equal(validResult({ ...result, reason: 'collected' }), false);
    assert.equal(validResult({ ...result, winnerId: actorId }), false);
});

test('client prediction normalizes diagonals, clips walls and obstacles, reconciles position and never predicts points', () => {
    const player = view.players[0];
    const state = { connection: 'online', snapshot: view, previous: null, receivedAt: 500,
        pending: [{ sequence: 6, axes: { x: 1, z: 1 }, action: 'collect' }] };
    const predicted = displayPosition(player, actorId, state, 550);
    assert.ok(Math.abs(Math.hypot(predicted.x-player.x, predicted.z-player.z) - .15) < 1e-8);
    assert.equal(predicted.score, undefined); assert.equal(player.score, 0);
    assert.deepEqual(displayPosition({ ...player, x: 11.75, z: 7.75 }, actorId, state, 550), { x: 11.75, z: 7.75 });
    assert.equal(displayPosition({ ...player, x: 3.74, z: 4 }, actorId, state, 550).x, 3.74);
    assert.deepEqual(displayPosition(player, actorId, { ...state, pending: [] }, 600), { x: player.x, z: player.z });
    const rival = { actorId: 'bob', x: 6, z: 5 };
    const previous = { players: [{ ...rival, x: 4, z: 4 }] };
    assert.deepEqual(displayPosition(rival, actorId, { ...state, previous }, 550), { x: 5, z: 4.5 });
    assert.deepEqual(displayPosition(rival, actorId, { ...state, previous }, 1500), { x: 6, z: 5 });
    assert.deepEqual(displayPosition(player, actorId, { ...state, connection: 'reconnecting' }, 550), { x: 2, z: 2 });
});
