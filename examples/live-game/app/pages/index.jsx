import { useState } from 'react';
import { navigate } from '@yellow-goose/react/navigation';
import { Frame, post, roomUrl } from '../components/Frame';

export default function Home({ identity, rooms = [], csrfToken }) {
    const [busy, setBusy] = useState(false), [error, setError] = useState('');
    async function enter(roomId) {
        if (busy) return;
        setBusy(true); setError('');
        try {
            const room = await post(roomId ? '/api/rooms/' + encodeURIComponent(roomId) + '/join' : '/api/rooms', {}, csrfToken);
            await navigate(roomUrl(room.roomId));
        } catch (failure) { setError(failure.message); }
        finally { setBusy(false); }
    }
    return <Frame identity={identity}><div className="lobby"><header className="lobby-intro">
        <h1>Match rooms</h1><p>Race another player to collect the three crystals before time runs out.</p>
    </header>{identity ? <>
        <div className="lobby-actions"><section><h2>Start a match</h2>
            <p>Create a room and share its ID with the second player.</p>
            <button data-testid="create-room" onClick={() => enter()} disabled={busy}>Create room</button></section>
            <form onSubmit={e => { e.preventDefault(); const id = new FormData(e.currentTarget).get('roomId').trim(); if (id) enter(id); }}>
                <label htmlFor="room-code">Join a room by ID</label><div className="join-row">
                    <input id="room-code" name="roomId" required maxLength="128" autoComplete="off"/>
                    <button disabled={busy}>Join room</button></div></form>
        </div><section className="room-list"><h2>Rooms</h2>{rooms.length ? <ul>{rooms.map(r => <li key={r.roomId}>
            <div><strong>{r.roomId}</strong><small>{r.members.length} / {r.capacity} players · {r.status}</small></div>
            {r.members.includes(identity) ? <a href={roomUrl(r.roomId)}>Open room</a> :
                <button onClick={() => enter(r.roomId)} disabled={busy || r.members.length >= r.capacity}>Join</button>}
        </li>)}</ul> : <p>No rooms yet.</p>}</section>
    </> : <a className="button" href="/login">Sign in to play</a>}{error && <p role="alert">{error}</p>}</div></Frame>;
}
