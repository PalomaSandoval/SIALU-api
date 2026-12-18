<?php

/**
 * Requests that could keep the API (one request at a time) busy: per-user limit on the expensive queries, cached
 * Orion node list (success and failure), bounded event pages and dates, applied range.
 */

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Modulos\Consultas\Eventos\ConsultaEventosController as Eventos;
use App\Modulos\Monitoreo\Disponibilidad\NodosOrionController;
use Carbon\CarbonImmutable;

final class OrionSimulado
{
    public static int $calls = 0;

    public static bool $down = false;
}

final class NodosOrionPrueba extends NodosOrionController
{
    protected function client(): App\Modulos\Integraciones\Orion\ClienteOrion
    {
        return new class extends App\Modulos\Integraciones\Orion\ClienteOrion
        {
            public function __construct() {}

            public function query(string $swql, array $parameters = []): array
            {
                OrionSimulado::$calls++;
                if (OrionSimulado::$down) {
                    throw new RuntimeException('Orion no responde (simulado)');
                }

                return [['NodeID' => 7, 'Caption' => ' sw-prueba ']];
            }
        };
    }
}

function signedIn(): CookieJar
{
    resetWorld();
    FakeDirectory::$instance->users = ['adminprueba' => ['password' => 'CLAVE-FICTICIA', 'group' => true]];
    FakeBaseDatos::$instance->addUser('adminprueba', 1, 'ADMINISTRADOR');
    T::$setup = fn ($app) => $app->bind(NodosOrionController::class, NodosOrionPrueba::class);
    $jar = new CookieJar;
    T::ok(login('adminprueba', 'CLAVE-FICTICIA', $jar)->getStatusCode() === 200, 'sesión de prueba iniciada');

    return $jar;
}

T::section('Lista de nodos Orion en caché');
$jar = signedIn();
OrionSimulado::$calls = 0;
$first = T::http('GET', '/api/v1/monitoreo/disponibilidad/nodos/orion', [], $jar);
$second = T::http('GET', '/api/v1/monitoreo/disponibilidad/nodos/orion', [], $jar);
T::ok($first->getStatusCode() === 200 && T::json($first)['data'] === [['node_id' => 7, 'nombre' => 'sw-prueba']], 'la lista se obtiene y normaliza');
T::ok($second->getStatusCode() === 200 && OrionSimulado::$calls === 1, 'la segunda petición sale de la caché (1 consulta a Orion)');

$jar = signedIn();
OrionSimulado::$calls = 0;
OrionSimulado::$down = true;
$codes = [];
for ($i = 0; $i < 3; $i++) {
    $codes[] = T::http('GET', '/api/v1/monitoreo/disponibilidad/nodos/orion', [], $jar)->getStatusCode();
}
OrionSimulado::$down = false;
T::ok($codes === [503, 503, 503] && OrionSimulado::$calls === 1, 'con Orion caído se responde 503 y solo la primera petición espera a Orion');

T::section('Límite por usuario en consultas costosas');
$jar = signedIn();
T::$config = ['security.consultas.per_minute' => 5];
$codes = [];
for ($i = 0; $i < 6; $i++) {
    $codes[] = T::http('GET', '/api/v1/consultas/eventos', [], $jar, ['desde' => '1999-01-01'])->getStatusCode();
}
echo '  códigos: '.implode(',', $codes)."\n";
T::ok(array_slice($codes, 0, 5) === [422, 422, 422, 422, 422] && $codes[5] === 429, 'las 5 primeras se atienden; la 6.ª → 429');
$other = T::http('GET', '/api/v1/monitoreo/amenazas/detalle', [], $jar, ['periodo' => 'custom', 'desde' => '1999-01-01', 'hasta' => '1999-01-02']);
T::ok($other->getStatusCode() === 429 && $other->headers->has('Retry-After'), 'el límite cubre también amenazas (mismo usuario)');
T::ok(T::http('GET', '/api/v1/me', [], $jar)->getStatusCode() === 200, 'las rutas ligeras (/me) no se ven afectadas');

T::section('Fechas y páginas de /consultas/eventos (se rechazan antes de consultar SQL Server)');
$jar = signedIn();
$tomorrow = CarbonImmutable::today('UTC')->addDay();
$cases = [
    'desde anterior a 2000-01-01' => [['desde' => '1999-12-31'], 'desde'],
    'hasta muy futura' => [['hasta' => '9999-12-31'], 'hasta'],
    'desde pasado mañana' => [['desde' => $tomorrow->addDay()->format('Y-m-d')], 'desde'],
    'hasta anterior a desde' => [['desde' => '2026-05-02', 'hasta' => '2026-05-01'], 'hasta'],
    'rango de 367 días' => [['desde' => '2025-01-01', 'hasta' => '2026-01-02'], 'hasta'],
    'página 201' => [['page' => 201], 'page'],
    'fecha inexistente' => [['desde' => '2026-02-30'], 'desde'],
];
foreach ($cases as $label => [$query, $field]) {
    $response = T::http('GET', '/api/v1/consultas/eventos', [], $jar, $query);
    $errors = T::json($response)['errors'] ?? [];
    T::ok($response->getStatusCode() === 422 && isset($errors[$field]), "$label → 422 en «{$field}»: ".($errors[$field][0] ?? '-'));
}
$response = T::http('GET', '/api/v1/monitoreo/amenazas/severidad', [], $jar, ['periodo' => 'custom', 'desde' => '1900-01-01', 'hasta' => '1900-01-02']);
T::ok($response->getStatusCode() === 422, 'amenazas: período personalizado con fechas extremas → 422');

T::section('Rango aplicado (Eventos::range)');
$today = CarbonImmutable::today('UTC');
$fmt = fn (array $r) => [$r['desde']->format('Y-m-d'), $r['hasta']->format('Y-m-d'), $r['origen']];
T::ok($fmt(Eventos::range(null, null)) === [$today->subDays(365)->format('Y-m-d'), $today->format('Y-m-d'), 'por_defecto'], 'sin fechas: 366 días hasta hoy');
T::ok($fmt(Eventos::range('2026-11-09', '2026-11-30')) === ['2026-11-09', '2026-11-30', 'solicitado'], 'ambas fechas: se respetan');
T::ok($fmt(Eventos::range('2020-03-01', null)) === ['2020-03-01', '2021-03-01', 'completado'], 'solo desde (histórico): 366 días desde esa fecha');
T::ok($fmt(Eventos::range($today->subDays(10)->format('Y-m-d'), null)) === [$today->subDays(10)->format('Y-m-d'), $today->format('Y-m-d'), 'completado'], 'solo desde reciente: hasta hoy, no más allá');
T::ok($fmt(Eventos::range($tomorrow->format('Y-m-d'), null)) === [$tomorrow->format('Y-m-d'), $tomorrow->format('Y-m-d'), 'completado'], 'solo desde = mañana: un día');
T::ok($fmt(Eventos::range(null, '2021-06-30')) === ['2020-06-30', '2021-06-30', 'completado'], 'solo hasta: 366 días que terminan en esa fecha');
T::ok($fmt(Eventos::range('2025-01-01', '2026-01-01')) === ['2025-01-01', '2026-01-01', 'solicitado'], 'exactamente 366 días: válido');
