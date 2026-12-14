<?php

/**
 * Rol de consulta (CONSULTA + permiso Usuario_Lectura). PHPUnit no está instalado: PHP plano, sale con 1 si algo falla.
 *
 *   php tests/Auth/ReadOnlyRoleTest.php
 *
 * Solo lectura sobre la base: los permisos efectivos salen de sp_AutorizacionPermisos con los datos reales
 * (1 = ADMINISTRADOR, 2 = CONSULTA). Las peticiones de escritura se rechazan en el middleware, antes de llegar
 * al controlador; ninguna escritura de ADMINISTRADOR se ejecuta. La sesión (con token CSRF) se simula en memoria.
 */

use App\Models\UserRole;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\Concerns\InteractsWithSession;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Support\Facades\Route;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array', 'security.login.throttle_enabled' => false]);

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'FAIL ').$name.($ok ? '' : ' — esperado '.var_export($expected, true).', obtenido '.var_export($actual, true))."\n";
}

/** Cliente HTTP en proceso con una sesión SIALU simulada para el rol indicado (null = sin sesión). */
function client(?string $role, int $idTipoUsuario): object
{
    $client = new class
    {
        use InteractsWithSession, MakesHttpRequests;

        public $app;
    };
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config(['session.driver' => 'array']);
    $client->app = $app;
    if ($role !== null) {
        // Token CSRF válido: el rechazo observado en escrituras es el de autorización, no el de CSRF (419).
        $client->withSession(['_token' => 'prueba-csrf', 'auth' => [
            'authenticated' => true,
            'user' => ['IdUsuario' => 0, 'IdTipoUsuario' => $idTipoUsuario, 'TipoUsuario' => $role, 'uid' => 'prueba'],
            'session_record_id' => 1, 'started_at' => time(), 'last_activity' => time(), 'regenerated_at' => time(),
        ]]);
    }

    return $client;
}
function status(?string $role, int $idTipoUsuario, string $method, string $uri): int
{
    return client($role, $idTipoUsuario)->json($method, '/api/v1'.$uri, $method === 'GET' ? [] : ['descripcion' => 'X'], ['X-CSRF-TOKEN' => 'prueba-csrf'])->getStatusCode();
}

// --- Roles vigentes: los roles antiguos SERVICIO y SOPORTE ya no existen.
check('roles vigentes', ['ADMINISTRADOR', 'CONSULTA'], UserRole::all());
check('SERVICIO no es válido', false, UserRole::isValid('SERVICIO'));
check('SOPORTE no es válido', false, UserRole::isValid('SOPORTE'));
check('constante SERVICE retirada', false, defined(UserRole::class.'::SERVICE'));
check('constante SUPPORT retirada', false, defined(UserRole::class.'::SUPPORT'));
check('CONSULTA es válido (sin distinguir mayúsculas)', true, UserRole::isValid(' consulta '));

// --- Rutas: todas las escrituras y todo /catalogos (salvo el icono público de fuentes) exigen ADMINISTRADOR.
$routes = array_filter(iterator_to_array(Route::getRoutes()), fn ($route) => str_starts_with($route->uri(), 'api/v1/'));
$open = ['api/v1/login', 'api/v1/logout', 'api/v1/csrf-token', 'api/v1/health', 'api/v1/me'];
$admin = fn ($route) => in_array('sialu.role:ADMINISTRADOR', $route->gatherMiddleware(), true);
$read = fn ($route) => in_array('sialu.read', $route->gatherMiddleware(), true);
$writes = array_filter($routes, fn ($route) => array_diff($route->methods(), ['GET', 'HEAD']) && ! in_array($route->uri(), $open, true));
check('hay rutas de escritura registradas', true, count($writes) > 20);
check('toda escritura exige ADMINISTRADOR', [], array_values(array_map(fn ($r) => implode('|', $r->methods()).' '.$r->uri(), array_filter($writes, fn ($r) => ! $admin($r)))));
check('ninguna escritura está en el grupo de consulta', [], array_values(array_map(fn ($r) => $r->uri(), array_filter($writes, $read))));
$catalogs = array_filter($routes, fn ($route) => str_starts_with($route->uri(), 'api/v1/catalogos/') && $route->uri() !== 'api/v1/catalogos/fuentes/{id}/icono');
check('todo /catalogos exige ADMINISTRADOR', [], array_values(array_map(fn ($r) => $r->uri(), array_filter($catalogs, fn ($r) => ! $admin($r)))));
check('el resto de rutas autenticadas exige consulta o ADMINISTRADOR', [], array_values(array_map(fn ($r) => $r->uri(), array_filter($routes,
    fn ($r) => ! in_array($r->uri(), $open, true) && ! $admin($r) && ! $read($r)))));
check('integraciones solo ADMINISTRADOR', true, $admin(Route::getRoutes()->match(Illuminate\Http\Request::create('/api/v1/integraciones/orion/estado'))));
check('usuarios LDAP solo ADMINISTRADOR', true, $admin(Route::getRoutes()->getByName('api.v1.usuarios-ldap.consultar')));

// --- Permisos efectivos reales (solo lectura): CONSULTA tiene USUARIO_LECTURA; claves comparadas sin distinguir mayúsculas.
$permissions = function (int $id) {
    $client = client(UserRole::READ_ONLY, $id);
    $client->app['session']->start();
    $request = Illuminate\Http\Request::create('/');
    $request->setLaravelSession($client->app['session']->driver());
    $client->app->instance('request', $request);

    return $client->app->make(AuthorizationService::class);
};
$consulta = $permissions(2);
check('CONSULTA tiene USUARIO_LECTURA (clave Usuario_Lectura en BD)', true, $consulta->hasPermission('USUARIO_LECTURA'));
check('CONSULTA: la clave también se acepta como Usuario_Lectura', true, $consulta->hasPermission('Usuario_Lectura'));
check('CONSULTA no tiene USUARIO_LDAP_CONSULTAR', false, $consulta->hasPermission('USUARIO_LDAP_CONSULTAR'));

// --- HTTP: sin sesión → 401.
check('GET /me sin sesión → 401', 401, status(null, 0, 'GET', '/me'));
check('GET consulta sin sesión → 401', 401, status(null, 0, 'GET', '/fuentes-navegacion'));

// --- HTTP: CONSULTA puede leer.
$readable = ['/fuentes-navegacion', '/monitoreo/disponibilidad/reporte-mensual/meses'];
foreach ($readable as $uri) {
    check("CONSULTA GET $uri → 200", 200, status('CONSULTA', 2, 'GET', $uri));
}
$me = client('CONSULTA', 2)->json('GET', '/api/v1/me');
check('CONSULTA GET /me → 200', 200, $me->getStatusCode());
check('/me expone USUARIO_LECTURA', true, in_array('USUARIO_LECTURA', $me->json('permissions') ?? [], true));

// --- HTTP: CONSULTA no administra catálogos ni escribe.
$denied = [
    ['GET', '/catalogos/fuentes'], ['GET', '/catalogos/ubicaciones'], ['GET', '/catalogos/circuitos-bestel'],
    ['GET', '/catalogos/tipos-usuarios'], ['GET', '/catalogos/permisos'], ['GET', '/catalogos/tipos-usuarios-permisos'],
    ['GET', '/catalogos/equivalencias-acciones'], ['GET', '/catalogos/campus'],
    ['GET', '/integraciones/orion/estado'], ['GET', '/integraciones/orion/cobertura'], ['GET', '/usuarios-ldap/consultar'],
    ['POST', '/catalogos/fuentes'], ['PUT', '/catalogos/fuentes/1'], ['POST', '/catalogos/fuentes/1/icono'],
    ['POST', '/catalogos/campus'], ['POST', '/catalogos/campus/1/desactivar'], ['POST', '/catalogos/campus/1/activar'],
    ['POST', '/catalogos/tipos-usuarios'], ['PUT', '/catalogos/tipos-usuarios/2'], ['POST', '/catalogos/tipos-usuarios/2/desactivar'],
    ['POST', '/catalogos/permisos'], ['POST', '/catalogos/tipos-usuarios-permisos'], ['POST', '/catalogos/tipos-usuarios-permisos/8/desactivar'],
    ['PUT', '/catalogos/equivalencias-acciones/1'], ['PUT', '/catalogos/circuitos-bestel/1'], ['POST', '/catalogos/circuitos-bestel/contactos'],
    // Métodos de escritura sobre rutas de consulta: no existen (405) y no llegan a ningún controlador.
    ['POST', '/consultas/eventos'], ['DELETE', '/monitoreo/amenazas/severidad'],
];
foreach ($denied as [$method, $uri]) {
    $code = status('CONSULTA', 2, $method, $uri);
    check("CONSULTA $method $uri rechazado", str_starts_with($uri, '/catalogos') || $method === 'GET' ? 403 : 405, $code);
}

// --- HTTP: un rol CONSULTA sin el permiso USUARIO_LECTURA vigente no consulta nada (IdTipoUsuario sin permisos).
check('CONSULTA sin USUARIO_LECTURA → 403', 403, status('CONSULTA', 999999, 'GET', '/fuentes-navegacion'));
// --- Roles antiguos o desconocidos: sin acceso a consulta ni a catálogos.
foreach (['SERVICIO', 'SOPORTE'] as $legacy) {
    check("$legacy GET consulta → 403", 403, status($legacy, 2, 'GET', '/fuentes-navegacion'));
    check("$legacy GET catálogo → 403", 403, status($legacy, 1, 'GET', '/catalogos/fuentes'));
}

// --- HTTP: ADMINISTRADOR conserva consulta y catálogos (solo lecturas).
check('ADMINISTRADOR GET /fuentes-navegacion → 200', 200, status('ADMINISTRADOR', 1, 'GET', '/fuentes-navegacion'));
check('ADMINISTRADOR GET /catalogos/fuentes → 200', 200, status('ADMINISTRADOR', 1, 'GET', '/catalogos/fuentes'));
check('ADMINISTRADOR GET /catalogos/tipos-usuarios → 200', 200, status('ADMINISTRADOR', 1, 'GET', '/catalogos/tipos-usuarios'));

echo $failures ? "\n$failures prueba(s) fallida(s).\n" : "\nTodas las pruebas pasaron.\n";
exit($failures ? 1 : 0);
