# yellow-goose/realtime

`Tickets` issues 256-bit single-use tickets backed by SQLite or MySQL. Construct it with a PDO connection, an array of exact browser origins and a callback `authorize(string $actorId, string $roomId): bool`. The callback looks up the current identity and membership on issuance and consumption.

Register `RealtimeModule($tickets, $identityProvider)` and run its migrations. The HTTP kernel uses the security package's `RequestAuthorizer` and `CsrfGuard`. Send an authenticated `POST /api/realtime/tickets` with `{"roomId":"…"}`, the browser's `Origin` and `X-CSRF-Token`. The response contains `ticket` and `expiresAt` (Unix seconds). The default lifetime is 30 seconds. SQL stores the SHA-256 digest and removes it on successful consumption. Issuance prunes expired rows.

Pass the ticket in the first WebSocket application frame. Keep it in memory for that connection attempt. A new connection needs a fresh ticket. The WebSocket host passes the handshake origin to `WireHandler::open` and holds one `Peer` object per socket until `detach`. `Peer::send` publishes a frame to that socket. Its `close` method takes a WebSocket status code and a reason. The host drives `WireHandler::tick` on its own timer.

The room protocol and simulation live in [game-server](../game-server/README.md). [realtime-openswoole](../realtime-openswoole/README.md) implements the WebSocket host.
