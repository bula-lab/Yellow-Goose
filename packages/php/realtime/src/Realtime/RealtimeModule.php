<?php
namespace ZoltaGaska\Realtime;

use ZoltaGaska\Http\{HttpException, Request, Response};
use ZoltaGaska\Module\{Module, Registry};
use ZoltaGaska\Security\{Identity, IdentityProvider};

final class RealtimeModule implements Module
{
    public function __construct(private Tickets $tickets, private IdentityProvider $auth) {}
    public function id(): string { return 'realtime'; }
    public function dependencies(): array { return []; }

    public function register(Registry $registry): void
    {
        $registry->migrations(dirname(__DIR__, 2) . '/migrations');
        $registry->policy('realtime.authenticated', static fn (?Identity $actor) => $actor !== null);
        $registry->route('realtime.ticket', 'POST', '/api/realtime', '/tickets', function (Request $request) {
            $actor = $this->auth->identity($request) ?? throw new HttpException(401, 'Sign in required.');
            $body = $request->json();
            if (array_keys($body) !== ['roomId'] || !is_string($body['roomId'])) throw new HttpException(422, 'Expected a room ID.');
            return Response::json($this->tickets->issue($actor->id, $body['roomId'], $request->header('Origin', '')), 201);
        }, ['realtime.authenticated']);
    }
}
