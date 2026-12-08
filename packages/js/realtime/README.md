# @yellow-goose/realtime

Import `createRealtimeClient` from the package root or `@yellow-goose/realtime/store` for a client without React. The constructor takes `roomId`, `matchId`, `actorId`, `websocketUrl` and `csrfToken`. Pass `validateSnapshot` and `validateResult` to check the application DTOs. The client performs no I/O until `start()`.

`start()` posts the room ID to `/api/realtime/tickets` with same-origin credentials and the CSRF header. After the server hello, the client sends the one-use ticket in its first WebSocket frame. Each reconnect fetches a fresh ticket and supplies the last room, epoch and tick as a cursor.

Subscribe through `subscribe(listener)` and read through `getState()`. Once the connection is `online`, call `sendInput({ x, z }, action?)` once per 50 ms simulation step for a held control. A false return drops that input. The client caps pending inputs at eight and stops sending when the browser socket already buffers more than 4 KiB. On disconnect, release all held controls. Inputs cover a single step and never replay after reconnect.

The snapshot contains authoritative application state. `sequence` tracks input sent by this client or accepted before the handshake, `acknowledged` tracks acceptance, and `applied` is the input sequence in the latest snapshot. `durableTick` identifies the last persisted checkpoint. Recovery from a new epoch can roll back progress after that checkpoint. The server sends `result` after it commits the outcome.

Import `useRealtimeRoom(options)` from `@yellow-goose/realtime/react` for React 19.3.1. Mount the hook in a layout keyed by room, match, actor and endpoint. It returns `[state, client]`, starts the connection after hydration and stops it on unmount. Non-React consumers call `stop()` and the unsubscribe function when leaving the room.
