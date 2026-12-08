const integer = value => Number.isSafeInteger(value) && value >= 0;
const record = value => value !== null && typeof value === 'object' && !Array.isArray(value);
const denied = new Set(['forbidden', 'access_denied', 'access_revoked', 'revoked', 'unauthorized']);
const initial = Object.freeze({
    connection: 'idle', epoch: null, tick: null, durableTick: null, sequence: 0, acknowledged: 0,
    applied: 0, snapshot: null, previous: null, receivedAt: 0, pending: [], result: null, error: null
});

function endpoint(address) {
    const url = new URL(address);
    if (!['ws:', 'wss:'].includes(url.protocol) || url.username || url.password || url.search || url.hash) {
        throw new Error('Expected a WebSocket endpoint without credentials, query or fragment.');
    }
    return url.href;
}

export function createRealtimeClient({
    roomId, actorId, matchId, websocketUrl, csrfToken, validateSnapshot = record,
    validateResult = record, fetchTicket = null, openSocket = url => new WebSocket(url),
    now = () => performance.now(), schedule = (fn, ms) => setTimeout(fn, ms),
    cancel = timer => clearTimeout(timer)
}) {
    if (![roomId, actorId, matchId].every(id => typeof id === 'string' && id.length)) {
        throw new Error('Room, actor and match are required.');
    }
    let state = initial, active = false, generation = 0, retries = 0;
    let socket = null, request = null, timer = null, phase = 'idle', lastInputAt = -Infinity;
    const listeners = new Set();

    function update(changes) {
        state = { ...state, ...changes };
        for (const notify of listeners) notify();
    }
    function later(fn, ms) {
        if (timer !== null) cancel(timer);
        timer = schedule(() => { timer = null; fn(); }, ms);
    }
    function close() {
        ++generation;
        if (timer !== null) cancel(timer);
        timer = null;
        request?.abort();
        request = null;
        if (socket) {
            socket.onopen = socket.onmessage = socket.onclose = socket.onerror = null;
            socket.close();
            socket = null;
        }
        phase = 'idle';
        lastInputAt = -Infinity;
    }
    function retry(reason) {
        close();
        if (!active) return;
        update({ connection: 'reconnecting', previous: null, pending: [], error: reason });
        later(connect, Math.min(5000, 250 * 2 ** Math.min(retries++, 5)));
    }
    function revoke(reason = 'Room access ended.') {
        close();
        active = false;
        update({ ...initial, connection: 'revoked', error: reason });
    }
    function watchdog() { later(() => retry('The server stopped responding.'), 5000); }

    async function ticket(signal) {
        if (fetchTicket) return fetchTicket({ roomId, signal });
        const token = typeof csrfToken === 'function' ? csrfToken() : csrfToken;
        const response = await fetch('/api/realtime/tickets', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', signal,
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
            body: JSON.stringify({ roomId })
        });
        if (!response.ok) throw Object.assign(new Error('Ticket request failed.'), { status: response.status });
        return response.json();
    }
    async function connect() {
        const attempt = ++generation;
        request = new AbortController();
        update({ connection: retries ? 'reconnecting' : 'connecting', error: null });
        watchdog();
        try {
            const url = endpoint(websocketUrl);
            let { ticket: secret } = await ticket(request.signal);
            if (attempt !== generation) return;
            request = null;
            if (typeof secret !== 'string' || !secret) throw new Error('Invalid ticket.');
            socket = openSocket(url);
            phase = 'hello';
            socket.onmessage = event => {
                if (attempt !== generation) return;
                try {
                    if (typeof event.data !== 'string' || event.data.length > 262144) throw new Error();
                    const packet = JSON.parse(event.data);
                    if (!record(packet)) throw new Error();
                    if (packet.type === 'error') {
                        if (denied.has(packet.code)) revoke();
                        else if (packet.code === 'replaced') revoke('This room was opened in another tab.');
                        else retry('The server declined the request.');
                    } else if (packet.type === 'hello' && phase === 'hello' && packet.version === 1) {
                        const auth = { type: 'auth', version: 1, roomId, ticket: secret };
                        if (state.tick !== null) auth.cursor = { roomId, epoch: state.epoch, tick: state.tick };
                        phase = 'auth';
                        socket.send(JSON.stringify(auth));
                        secret = null;
                    } else {
                        receive(packet);
                    }
                } catch { retry('Invalid server message.'); }
            };
            socket.onclose = socket.onerror = () => {
                if (attempt === generation) retry('Connection lost.');
            };
        } catch (error) {
            if (attempt !== generation) return;
            if ([401, 403, 404].includes(error.status)) revoke();
            else retry('Unable to connect.');
        }
    }

    function receive(p) {
        if (p.type === 'authenticated' && phase === 'auth') {
            if (p.version !== 1 || p.roomId !== roomId || p.matchId !== matchId || p.actorId !== actorId ||
                !integer(p.epoch) || p.epoch < 1 || !integer(p.sequence) || p.epoch < (state.epoch ?? 0)) throw new Error();
            const sameEpoch = p.epoch === state.epoch;
            if (sameEpoch && p.sequence < state.acknowledged) throw new Error();
            phase = 'snapshot';
            update({ ...(sameEpoch ? {} : initial), connection: 'synchronizing', epoch: p.epoch,
                sequence: p.sequence, acknowledged: p.sequence, pending: [], previous: null, error: null });
            watchdog();
            return;
        }
        if (phase !== 'snapshot' && phase !== 'live') throw new Error();
        if (p.type === 'snapshot') {
            if (p.roomId !== roomId || p.epoch !== state.epoch || !integer(p.tick)) throw new Error();
            if (state.tick !== null && (p.tick < state.tick || (p.tick === state.tick && phase === 'live'))) return;
            if (!integer(p.sequence) || p.sequence < state.applied || p.sequence > state.sequence ||
                !validateSnapshot(p.state) || (p.durableTick != null && (!integer(p.durableTick) || p.durableTick > p.tick)) ||
                (state.durableTick != null && (p.durableTick ?? -1) < state.durableTick)) throw new Error();
            const continuous = phase === 'live' && p.tick - state.tick <= 2;
            phase = 'live';
            retries = 0;
            update({ connection: 'online', tick: p.tick, durableTick: p.durableTick ?? null,
                previous: continuous ? state.snapshot : null, snapshot: p.state, applied: p.sequence,
                pending: state.pending.filter(input => input.sequence > p.sequence), receivedAt: now(), error: null });
            watchdog();
        } else if (p.type === 'ack' && phase === 'live') {
            if (p.epoch !== state.epoch || !integer(p.sequence) || p.sequence > state.sequence) throw new Error();
            if (p.sequence > state.acknowledged) update({ acknowledged: p.sequence });
        } else if (phase === 'live' && p.type === 'result' && p.roomId === roomId && p.matchId === matchId && validateResult(p.result)) {
            close();
            active = false;
            update({ connection: 'finished', result: p.result, pending: [], previous: null });
        } else {
            throw new Error();
        }
    }

    function sendInput(axes, action) {
        if (!active || phase !== 'live' || !record(axes) ||
            ![axes.x, axes.z].every(n => Number.isFinite(n) && Math.abs(n) <= 1) ||
            (action !== undefined && (typeof action !== 'string' || !action.length || action.length > 32))) return false;
        const time = now();
        if (time - lastInputAt < 45 || socket.readyState !== 1 || socket.bufferedAmount > 4096 ||
            state.pending.length >= 8) return false;
        const sequence = state.sequence + 1;
        if (!integer(sequence)) return false;
        const input = { type: 'input', sequence, axes: { x: axes.x, z: axes.z } };
        if (action !== undefined) input.action = action;
        try { socket.send(JSON.stringify(input)); }
        catch { retry('Unable to send input.'); return false; }
        lastInputAt = time;
        update({ sequence, pending: [...state.pending, input] });
        return true;
    }

    return {
        getState: () => state,
        subscribe(notify) { listeners.add(notify); return () => listeners.delete(notify); },
        start() {
            if (active || state.connection === 'revoked' || state.connection === 'finished') return;
            active = true;
            retries = 0;
            void connect();
        },
        stop() {
            active = false;
            close();
            if (state.connection !== 'revoked' && state.connection !== 'finished') {
                update({ connection: 'stopped', pending: [], previous: null });
            }
        },
        revoke, sendInput
    };
}
