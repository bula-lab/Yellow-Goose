# yellow-goose/game-server

`RoomStore($pdo, $eligible)` takes a fresh identity lookup `eligible(string $actorId): bool`. The owner creates a room and shares its ID with the second player. The configured capacity includes the owner, defaults to two and allows up to eight. Register `GameModule($rooms, $identityProvider)` alongside `RealtimeModule` and run their SQLite or MySQL migrations. Mount the HTTP kernel with `RequestAuthorizer` and `CsrfGuard`.

| HTTP route | Behavior |
| --- | --- |
| `GET /api/rooms` | Returns up to 100 of the actor's rooms in `items`. |
| `POST /api/rooms` | Accepts `{}` and returns the new room, including its server-generated `matchId`. |
| `POST /api/rooms/{roomId}/join` | Accepts `{}` and reserves a place while the match is active. |
| `GET /api/rooms/{roomId}` | Returns `roomId`, `matchId`, `ownerId`, `capacity`, `status` and currently eligible `members`. |
| `DELETE /api/rooms/{roomId}/members/{actorId}` | The owner removes another player. Removal also blocks that account from rejoining. |
| `GET /api/rooms/{roomId}/result` | Returns the room and match IDs with `result` set to null until finalization commits. |

## Runtime and recovery

Construct `RoomRuntime($tickets, $rooms, $simulation)` inside the worker. Both repositories receive a PDO created in that worker. The example runs the timer at 20 Hz, publishes full snapshots every two ticks and writes a checkpoint every 20 ticks. Each actor can queue four inputs. A server tick applies at most one per actor. Empty input means neutral controls. When everyone disconnects, the room keeps running for five seconds, then checkpoints and releases its lease. A later connection resumes it.

Implement `Simulation` in the application. `step` receives the current members, validated inputs and the server's fixed timestep. `view` projects the state for the recipient and the supplied current membership, including on the first snapshot after a restart. `result` returns null while playing and the server-computed receipt when finished. The [live-game example](../../../examples/live-game) supplies movement, collision and scoring rules.

SQL serializes ownership changes on the room row. Each takeover increments its epoch. Checkpoint and result transactions check the worker ID, epoch and lease expiry under the same lock. Before each live publication, including each replayed frame, the runtime rechecks the recipient and the lease. A frame already in transit can arrive after a takeover. The client discards frames from a superseded connection or epoch. Checkpoints store the version, tick, last applied sequence for each actor and simulation state. On finalization, the final checkpoint, closed status and unique receipt for `matchId` commit together. The final checkpoint separately records the highest accepted sequence, including queued inputs left unapplied when the match ended. Reconnecting to this epoch returns that number at authentication and the applied sequence in the final snapshot. A retry by the same authority returns the original receipt. The application must be able to read the stored simulation state before resuming a room after deployment.

After a database failure the host disconnects its clients and rebuilds the runtime with a fresh PDO. The next owner waits for the previous lease to expire, then restores the last committed checkpoint, or starts at tick zero if none exists. Inputs accepted after that checkpoint can be lost.

## Wire protocol version 1

| Direction and type | Fields and behavior |
| --- | --- |
| Server `hello` | Announces `version: 1`. |
| Client `auth` | Sends `version`, `roomId`, `ticket` and optional `cursor: {roomId,epoch,tick}`. Obtain a fresh HTTP ticket for every attempt. |
| Server `authenticated` | Returns `version`, `actorId`, `roomId`, `matchId`, `epoch` and highest accepted `sequence`. A second authenticated socket for the same player replaces the first. |
| Client `input` | Sends the next integer `sequence`, `axes: {x,z}` in [-1,1] and an optional action from the simulation's list. The runtime normalizes diagonal movement. |
| Server `ack` | Confirms input acceptance in memory with `epoch` and `sequence`. |
| Server `snapshot` | Includes `roomId`, `epoch`, `tick`, last applied `sequence`, `durableTick` (null before first commit) and the recipient's projected `state`. |
| Server `error` | Includes `code`. `invalid_sequence` and `queue_full` also include the last accepted sequence. `room_busy` and `lease_lost` allow a retry with a new ticket. `access_denied` and `replaced` close the connection. |
| Server `result` | Follows the final snapshot and carries `roomId`, `matchId` and the committed `result`. The server then closes with code 1000. |

The runtime retains up to 32 snapshot batches per active room by default. A matching cursor replays later snapshots for that actor. An expired, foreign or superseded cursor receives the current full snapshot. Membership changes clear retained history. At reconnect, start from the authoritative snapshot and the server's sequence. A changed epoch can move the tick and accepted sequence backwards.
