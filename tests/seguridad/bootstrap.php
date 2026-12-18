<?php

/**
 * Isolated harness for the security checks (no PHPUnit in this project).
 *
 * - Each request boots a fresh application, as `php -S` does, with storage_path() in a temporary folder: sessions,
 *   cache (rate limiter) and every log go there, never to storage/ of the project.
 * - The sqlsrv connection is replaced by an in-memory SQLite database and BaseDatos by FakeBaseDatos: nothing reaches
 *   SQL Server. LDAP is replaced by FakeDirectory: nothing reaches OpenLDAP. Only fictitious credentials are used.
 * - APP_ENV=testing so CSRF verification is skipped as in Laravel's own test kit.
 */

declare(strict_types=1);

use App\Modulos\Autenticacion\DirectorioLdap;
use App\Modulos\Autenticacion\RechazoLdap;
use App\Modulos\Compartido\BaseDatos;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'LOG_LEVEL' => 'debug', 'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file'] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require __DIR__.'/../../vendor/autoload.php';

final class T
{
    public static string $storage;

    public static int $passed = 0;

    public static array $failed = [];

    /** @var array<string, mixed> config overrides applied after each boot */
    public static array $config = [];

    /** Runs on every booted application (e.g. to replace a controller with a test double). */
    public static ?Closure $setup = null;

    public static function ok(bool $condition, string $message): void
    {
        if ($condition) {
            self::$passed++;
            echo "  ok   $message\n";
        } else {
            self::$failed[] = $message;
            echo "  FAIL $message\n";
        }
    }

    public static function section(string $title): void
    {
        echo "\n== $title\n";
    }

    public static function freshStorage(): void
    {
        self::$storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sialu-seguridad-'.bin2hex(random_bytes(6));
        foreach (['app', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views'] as $dir) {
            mkdir(self::$storage.'/'.$dir, 0700, true);
        }
    }

    /** Every log line written during the checks (temporary storage only). */
    public static function logs(): string
    {
        $text = '';
        foreach (glob(self::$storage.'/logs/*.log') ?: [] as $file) {
            $text .= file_get_contents($file);
        }

        return $text;
    }

    public static function boot(): Illuminate\Foundation\Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->useStoragePath(self::$storage);
        $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
        config(self::$config + [
            'database.default' => 'sqlsrv',
            'database.connections.sqlsrv' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'logging.default' => 'single',
            'logging.channels.single.path' => self::$storage.'/logs/laravel.log',
        ]);
        $app->instance(BaseDatos::class, FakeBaseDatos::$instance);
        $app->instance(DirectorioLdap::class, FakeDirectory::$instance);
        if (self::$setup) {
            (self::$setup)($app);
        }

        return $app;
    }

    /** One HTTP request through a freshly booted application. $jar keeps the browser's cookies. */
    public static function http(string $method, string $uri, array $body = [], ?CookieJar $jar = null, array $query = []): Response
    {
        $app = self::boot();
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $request = Request::create($uri.($query ? '?'.http_build_query($query) : ''), $method, [], $jar?->forPath($uri) ?? [], [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'],
            $body === [] ? null : json_encode($body));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $jar?->store($response);

        return $response;
    }

    public static function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true) ?? [];
    }
}

/** Cookies of one browser (values stay encrypted, as the browser keeps them). */
final class CookieJar
{
    /** @var array<string, array{value:string, path:string}> */
    public array $cookies = [];

    public function store(Response $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = ['value' => (string) $cookie->getValue(), 'path' => $cookie->getPath()];
            }
        }
    }

    public function forPath(string $uri): array
    {
        $out = [];
        foreach ($this->cookies as $name => $c) {
            if (str_starts_with($uri, rtrim($c['path'], '/')) || $c['path'] === '/') {
                $out[$name] = $c['value'];
            }
        }

        return $out;
    }
}

/**
 * Simulated OpenLDAP with the same observable steps as LdapService: unknown uid => CREDENCIALES without a user bind;
 * known uid => user bind (delay $bindDelayMs), then the group check (delay $groupDelayMs) only after a correct password.
 */
final class FakeDirectory implements DirectorioLdap
{
    public static self $instance;

    /** @var array<string, array{password:string, group:bool}> */
    public array $users = [];

    /** @var list<array{op:string, uid:string}> */
    public array $calls = [];

    public int $searchDelayMs = 0;

    public int $bindDelayMs = 0;

    public int $groupDelayMs = 0;

    public bool $down = false;

    public function authenticate(string $uid, #[\SensitiveParameter] string $password): array
    {
        $this->calls[] = ['op' => 'authenticate', 'uid' => $uid];
        if ($this->down) {
            throw new RuntimeException('LDAP simulado no disponible.');
        }
        usleep($this->searchDelayMs * 1000);
        $user = $this->users[$uid] ?? null;
        if ($user === null) {
            throw new RechazoLdap(RechazoLdap::CREDENCIALES);
        }
        usleep($this->bindDelayMs * 1000);
        if (! hash_equals($user['password'], $password)) {
            throw new RechazoLdap(RechazoLdap::CREDENCIALES);
        }
        usleep($this->groupDelayMs * 1000);
        if (! $user['group']) {
            throw new RechazoLdap(RechazoLdap::GRUPO);
        }

        return ['dn' => "uid=$uid,ou=People,dc=prueba", 'uid' => $uid, 'cn' => $uid, 'sn' => 'Prueba', 'givenName' => 'Prueba',
            'employeeNumber' => '1', 'mail' => "$uid@prueba.invalid", 'gidNumber' => 5003];
    }

    public function findUser(string $uid): ?array
    {
        return isset($this->users[$uid]) ? ['uid' => $uid] : null;
    }
}

/** Stored procedures of SIALU simulated in memory (users, sessions, permissions). */
class FakeBaseDatos extends BaseDatos
{
    public static self $instance;

    /** @var array<string, array<string, mixed>> uid => catcUsuarios row (as sp_catcUsuarios returns it) */
    public array $users = [];

    /** @var array<int, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<int, list<string>> IdTipoUsuario => permission keys */
    public array $permissions = [];

    public int $userLookupDelayMs = 0;

    public function __construct() {}

    public function addUser(string $uid, int $id, string $role, array $extra = []): void
    {
        $this->users[$uid] = $extra + ['IdUsuario' => $id, 'IdTipoUsuario' => $role === 'ADMINISTRADOR' ? 1 : 2,
            'TipoUsuario' => $role, 'Uid' => $uid, 'Vigente' => 1, 'Bloqueado' => 0, 'TipoUsuarioVigente' => 1];
    }

    public function callProcedureAll(string $procedure, array $parameters = []): array
    {
        if ($procedure === config('sialu.procedures.find_user')) {
            usleep($this->userLookupDelayMs * 1000);
            $row = $this->users[$parameters['Uid'] ?? ''] ?? null;

            return $row === null ? [] : [$row];
        }
        if ($procedure === config('sialu.procedures.sessions')) {
            return $this->session($parameters);
        }
        throw new RuntimeException("Procedimiento no simulado: $procedure");
    }

    public function fetchAll(string $sql, array $parameters = []): array
    {
        if (str_contains($sql, 'sp_AutorizacionPermisos')) {
            return array_map(fn ($k) => ['Clave' => $k], $this->permissions[(int) $parameters['IdTipoUsuario']] ?? []);
        }
        throw new RuntimeException('Consulta no simulada.');
    }

    public function execute(string $sql, array $parameters = []): PDOStatement
    {
        throw new RuntimeException('Escritura directa no simulada.');
    }

    private function session(array $p): array
    {
        $action = (int) $p['Accion'];
        if ($action === 1) {
            $id = count($this->sessions) + 1;
            $this->sessions[$id] = ['IdSesion' => $id, 'IdUsuario' => $p['IdUsuario'], 'Estatus_Sesion' => 'ACTIVA',
                'IP' => $p['IP'], 'HOST' => $p['HOST'], 'Fecha_Inicio' => date('Y-m-d H:i:s'), 'Fecha_Fin' => null];

            return [$this->sessions[$id]];
        }
        $id = (int) ($p['IdSesion'] ?? 0);
        if (! isset($this->sessions[$id])) {
            return [];
        }
        if ($action === 6 || $action === 7) {
            $this->sessions[$id]['Estatus_Sesion'] = $action === 6 ? 'CERRADA' : 'EXPIRADA';
            $this->sessions[$id]['Fecha_Fin'] = date('Y-m-d H:i:s');
        }

        return [$this->sessions[$id]];
    }
}

function resetWorld(): void
{
    T::freshStorage();
    T::$config = [];
    T::$setup = null;
    FakeDirectory::$instance = new FakeDirectory;
    FakeBaseDatos::$instance = new FakeBaseDatos;
}

function login(string $uid, string $password, ?CookieJar $jar = null): Response
{
    return T::http('POST', '/api/v1/login', ['uid' => $uid, 'password' => $password], $jar);
}

register_shutdown_function(function () {
    echo "\n".T::$passed.' correctas, '.count(T::$failed)." fallidas\n";
    foreach (T::$failed as $f) {
        echo "  - $f\n";
    }
    if (T::$failed) {
        exit(1);
    }
});
