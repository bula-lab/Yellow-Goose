<?php
namespace Arena;

use PDO;
use ZoltaGaska\Database\Migrator;
use ZoltaGaska\Frontend\{Assets, PageData, V8JsRenderer};
use ZoltaGaska\Http\{Application, HttpException, Kernel, Request, Response};
use ZoltaGaska\GameServer\{GameModule, RoomRuntime, RoomStore};
use ZoltaGaska\Realtime\{RealtimeModule, Tickets};
use ZoltaGaska\Security\{CsrfGuard, Gate, Identity, RequestAuthorizer, Session, SessionAuthenticator};
use ZoltaGaska\Module\Registry;

final class Site
{
    public readonly PDO $db;
    public readonly RoomStore $rooms;
    public readonly Tickets $tickets;
    public readonly SessionAuthenticator $auth;
    public readonly Registry $registry;
    private Kernel $kernel;
    private string $sessions;
    private string $data;

    public function __construct(private string $root, string $data, public readonly array $origins, private string $websocketUrl)
    {
        $resolved = realpath($data);
        $public = realpath($root . '/public');
        if (!$resolved || $resolved === $public || ($public && str_starts_with($resolved, $public . DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('Initialize LIVE_DATA_DIR outside the public directory.');
        }
        $url = parse_url($websocketUrl);
        if (!is_array($url) || !in_array($url['scheme'] ?? '', ['ws', 'wss'], true) || empty($url['host'])
            || ($url['path'] ?? '') !== '/ws' || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new \InvalidArgumentException('LIVE_WS_URL must be a ws/wss URL ending with /ws, without credentials or query.');
        }
        $this->data = $resolved;
        $this->sessions = $resolved . '/sessions';
        if (!getenv('GASKA_SESSION_PATH')) session_save_path($this->sessions);
        $this->db = self::connect($resolved);
        $accounts = new Accounts($this->db);
        $this->auth = new SessionAuthenticator($accounts);
        $this->rooms = new RoomStore($this->db, [$accounts, 'eligible']);
        $this->tickets = new Tickets($this->db, $origins, [$this->rooms, 'authorized']);
        $this->registry = Registry::boot([new GameModule($this->rooms, $this->auth), new RealtimeModule($this->tickets, $this->auth), new ArenaModule($this->auth)]);
        $this->kernel = new Kernel($this->registry, new RequestAuthorizer($this->auth, new Gate($this->registry->policies()),
            new CsrfGuard([Session::class, 'csrfToken'])));
    }

    private static function connect(string $data): PDO
    {
        $db = new PDO('sqlite:' . $data . '/arena.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA foreign_keys=ON');
        $db->exec('PRAGMA busy_timeout=1000');
        return $db;
    }

    public static function roomRuntimeFactory(string $data, array $origins): \Closure
    {
        return static function () use ($data, $origins): RoomRuntime {
            $db = self::connect($data);
            $accounts = new Accounts($db);
            $rooms = new RoomStore($db, [$accounts, 'eligible']);
            return new RoomRuntime(new Tickets($db, $origins, [$rooms, 'authorized']), $rooms, new ArenaSimulation());
        };
    }

    public function handle(Request $request): Response
    {
        $application = new Application($this->root . '/app/pages', new Assets($this->root . '/public/build'), Session::csrfToken(),
            renderer: getenv('GASKA_SSR') === '0' ? null : new V8JsRenderer($this->root . '/build/ssr/server.js', allowLegacyBundle: false),
            document: ['title' => 'Relay arena'], moduleKernel: $this->kernel, loaderContext: $this);
        $response = $application->handle($request);
        return new Response($response->body, $response->status, ['Cache-Control' => 'private, no-store',
            'Vary' => trim(($response->headers['Vary'] ?? '') . ', Cookie', ', ')] + $response->headers);
    }

    public function migrate(): array
    {
        if (!is_dir($this->sessions) && !mkdir($this->sessions, 0700) && !is_dir($this->sessions)) throw new \RuntimeException('Cannot initialize private sessions.');
        return (new Migrator($this->db, $this->root . '/migrations', $this->registry->migrationDirectories()))->migrate();
    }

    public function seed(string $password): void
    {
        if (strlen($password) < 12 || strlen($password) > 72) throw new \InvalidArgumentException('LIVE_PLAYER_PASSWORD must contain 12–72 bytes.');
        $insert = $this->db->prepare('INSERT INTO arena_accounts (id,login,password_hash,enabled) VALUES (?,?,?,1) ON CONFLICT(id) DO NOTHING');
        foreach (['alice', 'bob', 'charlie'] as $login) $insert->execute([$login, $login, password_hash($password, PASSWORD_DEFAULT)]);
    }

    private function actor(Request $request): Identity
    {
        return $this->auth->identity($request) ?? throw new HttpException(401, 'Sign in required.');
    }

    public function home(Request $request): PageData
    {
        $actor = $this->auth->identity($request);
        return new PageData(['identity' => $actor?->id, 'rooms' => $actor ? $this->rooms->rooms($actor->id) : []], 'Rooms | Relay arena');
    }

    public function room(Request $request, string $id): PageData
    {
        $actor = $this->actor($request);
        $room = $this->rooms->describe($actor->id, $id);
        $panel = $request->query('panel', 'arena');
        $dialog = $request->query('dialog');
        if (!in_array($panel, ['arena','players','results'], true) || !in_array($dialog, [null,'help'], true)) throw new HttpException(400, 'Unknown arena view.');
        return new PageData(['room' => $room, 'websocketUrl' => $this->websocketUrl, 'identityId' => $actor->id, 'panel' => $panel, 'dialog' => $dialog], 'Crystal relay | Arena');
    }
}
