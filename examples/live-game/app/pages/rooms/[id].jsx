import { createContext, useContext } from 'react';
import { navigate } from '@yellow-goose/react/navigation';
import { WorkspaceShell } from '@yellow-goose/react/workspace';
import { useRealtimeRoom } from '@yellow-goose/realtime/react';
import { Dialog } from '@yellow-goose/ui/dialog';
import { Frame, roomUrl } from '../../components/Frame';
import { Arena } from '../../components/Arena';
import { validView, validResult } from '../../components/positions.js';

const RoomContext = createContext(null);
const panels = { arena: 'Arena', players: 'Players', results: 'Results' };
const status = { idle: 'Waiting', connecting: 'Connecting', synchronizing: 'Synchronizing',
    online: 'Connected', reconnecting: 'Reconnecting', stopped: 'Offline', revoked: 'Access ended', finished: 'Finished' };

function Players({ players, actorId }) {
    return <ul className="players">{players.map(p => <li key={p.actorId} data-testid={'player-' + p.actorId}
        data-x={p.x} data-z={p.z} data-score={p.score}>
        <div className={'dot ' + (p.actorId === actorId ? 'own' : '')}></div>
        <div><strong>{p.actorId}</strong><small>{p.actorId === actorId ? 'You' : 'Opponent'}</small></div>
        <b>{p.score}<small> pts</small></b></li>)}</ul>;
}

function Result({ result }) {
    return <section data-testid="match-result"><h2>Match result</h2>{result ? <>
        <h3>{result.winnerId ? result.winnerId + ' wins' : 'Draw'}</h3>
        <p>{result.reason === 'timeout' ? 'Time expired.' : 'All crystals collected.'}</p>
        <ul>{result.scores.map(s => <li key={s.actorId}>{s.actorId} · {s.score} pts</li>)}</ul>
    </> : <p>The server will publish the final scores here.</p>}</section>;
}

function Layout({ room, websocketUrl, identityId, csrfToken, panel = 'arena', dialog, children }) {
    const [state, client] = useRealtimeRoom({ ...room, actorId: identityId, websocketUrl, csrfToken,
        validateSnapshot: validView, validateResult: validResult });
    const view = state.snapshot;
    return <Frame identity={identityId}><WorkspaceShell className="workspace">
        <header className="match-heading"><div><a className="back" href="/">← All rooms</a><h1>Crystal relay</h1></div>
            <span className="connection" data-testid="connection" data-state={state.connection}>{status[state.connection]}</span></header>
        <div className="match-meta"><span>Room <code data-testid="room-id">{room.roomId}</code></span>
            {view && <><b data-testid="match-status" data-status={view.status}>
                {{ waiting: 'Waiting for a second player', running: 'In play', finished: 'Match finished' }[view.status]}</b>
                <span>Time <b>{Math.ceil(view.remainingTicks / 20)}s</b></span></>}</div>
        <div className="board"><Arena state={state} client={client} actorId={identityId} interactive={!dialog}/>
            <aside><nav className="tabs" aria-label="Room panels">{Object.entries(panels).map(([id, name]) =>
                <a key={id} href={roomUrl(room.roomId, id)} aria-current={panel === id ? 'page' : undefined}>{name}</a>)}</nav>
                <RoomContext.Provider value={{ room, actorId: identityId, state }}>{children}</RoomContext.Provider>
            </aside></div>
        <footer className="telemetry"><span>Epoch <b data-testid="epoch">{state.epoch ?? '—'}</b></span>
            <span>Tick <b data-testid="tick">{state.tick ?? '—'}</b></span>
            <span>Checkpoint <b data-testid="durable-tick">{state.durableTick ?? '—'}</b></span></footer>
    </WorkspaceShell></Frame>;
}

export default function Room({ panel = 'arena', dialog }) {
    const { state, room, actorId } = useContext(RoomContext);
    const view = state.snapshot;
    if (state.connection === 'revoked') return <p role="alert">{state.error}</p>;
    return <>
        {panel !== 'results' && <section><h2>{panel === 'players' ? 'Players' : 'Live score'}</h2>
            {view ? <Players players={view.players} actorId={actorId}/> : <p>Waiting for players…</p>}</section>}
        {(panel === 'results' || state.result) && <Result result={state.result}/>}
        {panel === 'arena' && view && <p>{view.coins.length} {view.coins.length === 1 ? 'crystal' : 'crystals'} remaining</p>}
        <a className="help-link" href={roomUrl(room.roomId, panel, true)}>How to play</a>
        <Dialog open={Boolean(dialog)} onClose={() => void navigate(roomUrl(room.roomId, panel))} title="How to play">
            <p>Move with WASD, the arrow keys or the directional buttons. Stand beside a crystal and press Space or Collect.</p>
            <p>Each crystal earns one point. The highest score wins when time expires or all crystals are collected.</p>
        </Dialog>
    </>;
}
Room.getLayout = (page, props) => <Layout key={JSON.stringify([props.room.roomId, props.room.matchId, props.identityId, props.websocketUrl])}
    {...props}>{page}</Layout>;
