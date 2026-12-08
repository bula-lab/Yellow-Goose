export function Frame({ identity, children }) {
    return <><header className="mast"><a className="wordmark" href="/">
        <span aria-hidden="true" className="brand-mark">◆</span> Relay Arena
    </a><nav aria-label="Main"><a href="/">Rooms</a>{identity ? <span>{identity}</span> : <a href="/login">Sign in</a>}</nav>
    </header><main>{children}</main></>;
}

export async function post(path, data, csrfToken) {
    const response = await fetch(path, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken }, body: JSON.stringify(data)
    });
    const body = await response.json();
    if (!response.ok) throw new Error(typeof body.error === 'string' ? body.error : 'Request failed.');
    return body;
}

export function roomUrl(roomId, panel, help = false) {
    const path = '/rooms/' + encodeURIComponent(roomId);
    return panel ? path + '?panel=' + panel + (help ? '&dialog=help' : '') : path;
}
