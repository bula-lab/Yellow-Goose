<?php
namespace Arena;

use ZoltaGaska\Http\{HttpException, Request};
use ZoltaGaska\Module\{Module, Registry};
use ZoltaGaska\Security\{Session, SessionAuthenticator};

final class ArenaModule implements Module
{
    public function __construct(private SessionAuthenticator $auth) {}
    public function id(): string { return 'arena'; }
    public function dependencies(): array { return ['game-server', 'realtime']; }
    public function register(Registry $registry): void
    {
        $registry->policy('arena.session', static fn () => true);
        $registry->route('arena.session', 'GET', '/api/auth', '/session', fn (Request $request) =>
            ['identity' => $this->auth->identity($request)?->id, 'csrfToken' => Session::csrfToken()], ['arena.session']);
        $registry->route('arena.login', 'POST', '/api/auth', '/login', function (Request $request) {
            $data = $request->json();
            if (array_diff(array_keys($data), ['login','password']) || !is_string($data['login'] ?? null) || !is_string($data['password'] ?? null)
                || strlen($data['login']) > 120 || strlen($data['password']) > 1024) throw new HttpException(422, 'Invalid login data.');
            return ['identity' => $this->auth->login($data['login'], $data['password'])->id, 'csrfToken' => Session::csrfToken()];
        }, ['arena.session']);
        $registry->route('arena.logout', 'POST', '/api/auth', '/logout', function (Request $request) {
            if ($request->json()) throw new HttpException(422, 'Unknown logout fields.');
            $this->auth->logout();
            return ['identity' => null, 'csrfToken' => Session::csrfToken()];
        }, ['arena.session']);
    }
}
