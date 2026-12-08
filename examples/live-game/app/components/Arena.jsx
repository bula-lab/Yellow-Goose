import { useCallback, useEffect, useRef } from 'react';
import { displayPosition } from './positions.js';

const keys = {
    ArrowLeft: 'left', KeyA: 'left', ArrowRight: 'right', KeyD: 'right',
    ArrowUp: 'up', KeyW: 'up', ArrowDown: 'down', KeyS: 'down'
};

function Controls({ client, enabled }) {
    const held = useRef(new Map()), collect = useRef(false);
    useEffect(() => {
        const reset = () => { held.current.clear(); collect.current = false; };
        reset();
        if (!enabled) return;
        function keyDown(event) {
            if (event.defaultPrevented || event.altKey || event.metaKey || event.ctrlKey || document.hidden ||
                event.target?.closest?.('input,textarea,select,dialog,[contenteditable=true]')) return;
            if (event.code === 'Space' && event.target?.closest?.('button,a')) return;
            if (keys[event.code]) {
                if (!event.repeat) held.current.set(event.code, keys[event.code]);
            }
            else if (event.code === 'Space') {
                if (!event.repeat) collect.current = true;
            } else return;
            event.preventDefault();
        }
        function keyUp(event) { held.current.delete(event.code); }
        const inputTimer = setInterval(() => {
            const values = new Set(held.current.values());
            const x = Number(values.has('right')) - Number(values.has('left'));
            const z = Number(values.has('down')) - Number(values.has('up'));
            const action = collect.current ? 'collect' : undefined;
            collect.current = false;
            if (!document.hidden && (x || z || action)) client.sendInput({ x, z }, action);
        }, 50);
        window.addEventListener('keydown', keyDown);
        window.addEventListener('keyup', keyUp);
        window.addEventListener('blur', reset);
        document.addEventListener('visibilitychange', reset);
        return () => {
            clearInterval(inputTimer);
            window.removeEventListener('keydown', keyDown);
            window.removeEventListener('keyup', keyUp);
            window.removeEventListener('blur', reset);
            document.removeEventListener('visibilitychange', reset);
            reset();
        };
    }, [enabled, client]);
    return <div className="controls">
        <div className="direction-pad" aria-label="Move">
            {Object.entries({ up: '↑', left: '←', down: '↓', right: '→' }).map(([dir, arrow]) =>
                <button key={dir} className={'move-' + dir} aria-label={'Move ' + dir} disabled={!enabled}
                    onPointerDown={e => { e.currentTarget.setPointerCapture(e.pointerId); held.current.set(e.pointerId, dir); }}
                    onLostPointerCapture={e => held.current.delete(e.pointerId)}
                    onPointerUp={e => held.current.delete(e.pointerId)}
                    onPointerCancel={e => held.current.delete(e.pointerId)}>{arrow}</button>)}
        </div>
        <button data-testid="collect" className="collect" disabled={!enabled}
            onClick={() => { collect.current = true; }}>Collect</button>
        <span className="key-hint"><kbd>WASD</kbd> or arrows to move · <kbd>Space</kbd> to collect</span>
    </div>;
}

function Marker({ player, own, nodes }) {
    const initial = useRef({ x: player.x, z: player.z });
    const id = player.actorId;
    const attach = useCallback(node => {
        if (!node) { nodes.current.delete(id); return; }
        node.setAttribute('transform', 'translate(' + initial.current.x + ' ' + initial.current.z + ')');
        nodes.current.set(id, node);
    }, [nodes, id]);
    return <g ref={attach}>
        <circle r=".29" fill={own ? '#f6b181' : '#91c9fa'} stroke="#152023" strokeWidth=".06"/>
        <circle cx="-.07" cy="-.06" r=".063" fill="#fff" opacity=".85"/>
        <text y="-.42" textAnchor="middle" fill="#f2f4e9" fontSize=".24">{id}</text></g>;
}

function Field({ state, client, actorId }) {
    const nodes = useRef(new Map());
    useEffect(() => {
        let frame, previousTime;
        const current = new Map();
        // Read the latest snapshot in the animation loop without re-rendering React at display Hz.
        function draw(time) {
            const latest = client.getState();
            for (const p of latest.snapshot?.players || []) {
                const target = displayPosition(p, actorId, latest, time);
                const last = current.get(p.actorId);
                if (last && p.actorId === actorId && latest.previous && latest.connection === 'online') {
                    const mix = 1 - Math.exp(-Math.max(0, time - previousTime) / 35);
                    target.x = last.x + (target.x - last.x) * mix;
                    target.z = last.z + (target.z - last.z) * mix;
                }
                current.set(p.actorId, target);
                nodes.current.get(p.actorId)?.setAttribute('transform', 'translate(' + target.x + ' ' + target.z + ')');
            }
            previousTime = time;
            if (latest.connection === 'online') frame = requestAnimationFrame(draw);
        }
        draw(performance.now());
        return () => cancelAnimationFrame(frame);
    }, [client, actorId, state.epoch, state.connection]);

    const view = state.snapshot;
    const width = view.bounds.width, depth = view.bounds.depth;
    return <svg className="field" viewBox={[-0.25, -0.25, width + 0.5, depth + 0.5].join(' ')}
        role="img" aria-label="Arena with live player positions, obstacles and coins">
        <defs><pattern id="arena-grid" width="1" height="1" patternUnits="userSpaceOnUse">
            <path d="M 1 0 H 0 V 1" fill="none" stroke="#354446" strokeWidth=".025"/>
            <circle cx=".5" cy=".5" r=".017" fill="#4e6262"/></pattern></defs>
        <rect width={width} height={depth} fill="#1c2a2c" rx=".12"/>
        <rect width={width} height={depth} fill="url(#arena-grid)" stroke="#718383" strokeWidth=".035" rx=".12"/>
        {view.obstacles.map((o, i) => <g key={i} transform={'translate(' + (o.x-o.width/2) + ' ' + (o.z-o.depth/2) + ')'}>
            <rect width={o.width} height={o.depth} rx=".08" fill="#5b6c6d" stroke="#9caeaa" strokeWidth=".05"/>
            <path d={'M.12 .12h' + Math.max(0,o.width-.24)} stroke="#c2cebf" strokeWidth=".035"/></g>)}
        {view.coins.map(c => <g key={c.id} transform={'translate(' + c.x + ' ' + c.z + ')'}>
            <circle r=".34" fill="#c1ef72" opacity=".12"/><path d="M0 -.24 .19 0 0 .24 -.19 0Z" fill="#d3ff87"/>
            <path d="M0 -.14V.14" stroke="#79ab49" strokeWidth=".035"/></g>)}
        {view.players.map(p => <Marker key={p.actorId} player={p} own={p.actorId === actorId} nodes={nodes}/>)}
    </svg>;
}

export function Arena({ state, client, actorId, interactive }) {
    return <section className="arena" data-testid="arena" aria-label="Live arena">
        <div className="arena-field">{state.snapshot ? <Field state={state} client={client} actorId={actorId}/>
            : <p className="placeholder">{state.connection === 'revoked' ? 'Room access ended.' : 'Waiting for the arena…'}</p>}</div>
        <Controls client={client} enabled={interactive && state.connection === 'online' && state.snapshot?.status === 'running'}/>
    </section>;
}
