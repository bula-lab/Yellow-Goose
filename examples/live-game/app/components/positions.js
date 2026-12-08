const finite = Number.isFinite;
const whole = n => Number.isSafeInteger(n) && n >= 0;
const id = value => typeof value === 'string' && value.length > 0 && value.length <= 128;
const point = value => value && finite(value.x) && finite(value.z);
const list = (items, limit, check) => Array.isArray(items) && items.length <= limit && items.every(check);
const distinct = values => new Set(values).size === values.length;

export function validView(view) {
    return view && ['waiting', 'running', 'finished'].includes(view.status) && whole(view.remainingTicks) &&
        view.bounds && [view.bounds.width, view.bounds.depth].every(n => finite(n) && n > 0.5) &&
        list(view.players, 2, p => point(p) && id(p.actorId) && whole(p.score)) &&
        distinct(view.players.map(p => p.actorId)) &&
        list(view.coins, 3, c => point(c) && id(c.id)) && distinct(view.coins.map(c => c.id)) &&
        list(view.obstacles, 16, o => point(o) && [o.width, o.depth].every(n => finite(n) && n > 0));
}

export function validResult(result) {
    return result && ['collected', 'timeout'].includes(result.reason) &&
        list(result.scores, 2, p => p && id(p.actorId) && whole(p.score)) &&
        (result.scores.length > 0 || result.reason === 'timeout') &&
        distinct(result.scores.map(p => p.actorId)) &&
        (result.winnerId === null || result.scores.some(p => p.actorId === result.winnerId));
}

function step(position, axes, view) {
    const radius = 0.25, stride = 0.15 / Math.max(1, Math.hypot(axes.x, axes.z));
    const limit = (p, size) => Math.min(size - radius, Math.max(radius, p));
    const blocked = (x, z) => view.obstacles.some(o => Math.abs(x - o.x) < o.width / 2 + radius &&
        Math.abs(z - o.z) < o.depth / 2 + radius);
    let x = limit(position.x + axes.x * stride, view.bounds.width);
    if (blocked(x, position.z)) x = position.x;
    let z = limit(position.z + axes.z * stride, view.bounds.depth);
    if (blocked(x, z)) z = position.z;
    return { x, z };
}

export function displayPosition(player, actorId, state, time) {
    if (state.connection !== 'online' || state.snapshot.status !== 'running') return { x: player.x, z: player.z };
    if (player.actorId === actorId) {
        return state.pending.reduce((position, input) => step(position, input.axes, state.snapshot),
            { x: player.x, z: player.z });
    }
    const previous = state.previous?.players.find(p => p.actorId === player.actorId);
    if (!previous) return { x: player.x, z: player.z };
    const t = Math.max(0, Math.min(1, (time - state.receivedAt) / 100));
    return { x: previous.x + (player.x - previous.x) * t, z: previous.z + (player.z - previous.z) * t };
}
