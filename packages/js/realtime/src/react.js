import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { createRealtimeClient } from './store.js';

// The owning layout is keyed by the authenticated room and identity.
export function useRealtimeRoom(options) {
    const token = useRef(options.csrfToken);
    token.current = options.csrfToken;
    const [client] = useState(() => createRealtimeClient({ ...options, csrfToken: () => token.current }));
    const state = useSyncExternalStore(client.subscribe, client.getState, client.getState);
    useEffect(() => {
        const online = () => navigator.onLine === false ? client.stop() : client.start();
        online();
        window.addEventListener('online', online);
        window.addEventListener('offline', online);
        return () => {
            window.removeEventListener('online', online);
            window.removeEventListener('offline', online);
            client.stop();
        };
    }, [client]);
    return [state, client];
}
