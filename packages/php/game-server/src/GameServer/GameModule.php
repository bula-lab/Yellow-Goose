<?php
namespace ZoltaGaska\GameServer;

use ZoltaGaska\Http\{HttpException, Request, Response};
use ZoltaGaska\Module\{Module, Registry};
use ZoltaGaska\Security\{Identity, IdentityProvider};

final class GameModule implements Module
{
    public function __construct(private RoomStore $rooms, private IdentityProvider $auth) {}
    public function id(): string { return 'game-server'; }
    public function dependencies(): array { return ['realtime']; }

    public function register(Registry $registry): void
    {
        $registry->migrations(dirname(__DIR__, 2) . '/migrations');
        $registry->policy('game.authenticated', static fn (?Identity $actor) => $actor !== null);
        $route = fn (string $id, string $method, string $path, callable $handler) =>
            $registry->route('game.' . $id, $method, '/api/rooms', $path, $handler, ['game.authenticated']);
        $actor = fn (Request $r) => $this->auth->identity($r)?->id ?? throw new HttpException(401, 'Sign in required.');
        $route('rooms', 'GET', '', fn ($r) => ['items' => $this->rooms->rooms($actor($r))]);
        $route('create', 'POST', '', function ($r) use ($actor) {
            $this->emptyBody($r);
            return Response::json($this->rooms->create($actor($r)), 201);
        });
        $route('join', 'POST', '/{roomId}/join', function ($r, $p) use ($actor) {
            $this->emptyBody($r);
            return $this->rooms->join($actor($r), $p['roomId']);
        });
        $route('describe', 'GET', '/{roomId}', fn ($r, $p) => $this->rooms->describe($actor($r), $p['roomId']));
        $route('result', 'GET', '/{roomId}/result', fn ($r, $p) => $this->rooms->readResult($actor($r), $p['roomId']));
        $route('revoke', 'DELETE', '/{roomId}/members/{actorId}', fn ($r, $p) => $this->rooms->revoke($actor($r), $p['roomId'], $p['actorId']));
    }

    private function emptyBody(Request $request): void
    {
        if ($request->json() !== []) throw new HttpException(422, 'Expected an empty object.');
    }
}
