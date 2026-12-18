<?php

/**
 * Timing oracle of the login, measured against a simulated directory with fixed delays (search 20 ms, user bind
 * 40 ms, group check 30 ms) and a simulated SIALU user lookup (5 ms). Every rejection answers 401 with the same text;
 * only the time could tell the cases apart.
 *
 * Expected after the fix (SIALU user checked before LDAP):
 * - an uid that is not an active SIALU user never reaches LDAP: no password check, no LDAP lockout, same time whether
 *   or not the password is right;
 * - what remains observable is only "the uid is an active SIALU user" (it takes the LDAP path).
 */

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Modulos\Autenticacion\AutenticacionService;

resetWorld();
$dir = FakeDirectory::$instance;
$db = FakeBaseDatos::$instance;
[$dir->searchDelayMs, $dir->bindDelayMs, $dir->groupDelayMs, $db->userLookupDelayMs] = [20, 40, 30, 5];
$good = 'CLAVE-FICTICIA-OK';
$dir->users = [
    'registrado' => ['password' => $good, 'group' => true],
    'ldapsolo' => ['password' => $good, 'group' => true],   // in the directory, not a SIALU user
    'bloqueado' => ['password' => $good, 'group' => true],
];
$db->addUser('registrado', 1, 'ADMINISTRADOR');
$db->addUser('bloqueado', 2, 'ADMINISTRADOR', ['Bloqueado' => 1]);

$app = T::boot();

function attempt(Illuminate\Foundation\Application $app, string $uid, string $password): array
{
    $request = Illuminate\Http\Request::create('/api/v1/login', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
    $request->setLaravelSession($app['session']->driver());
    $app->instance('request', $request);
    $app->forgetScopedInstances();
    $before = count(FakeDirectory::$instance->calls);
    $start = hrtime(true);
    try {
        $app->make(AutenticacionService::class)->login($uid, $password);
        $result = 'ok';
    } catch (App\Modulos\Autenticacion\AutenticacionException $e) {
        $result = $e->reason();
    }

    return [(hrtime(true) - $start) / 1e6, $result, count(FakeDirectory::$instance->calls) - $before];
}

function median(array $values): float
{
    sort($values);

    return $values[intdiv(count($values), 2)];
}

$cases = [
    'uid inexistente' => ['nadie', 'X-FICTICIA'],
    'LDAP sin SIALU, clave mala' => ['ldapsolo', 'X-FICTICIA'],
    'LDAP sin SIALU, clave buena' => ['ldapsolo', $good],
    'SIALU bloqueado, clave mala' => ['bloqueado', 'X-FICTICIA'],
    'SIALU bloqueado, clave buena' => ['bloqueado', $good],
    'SIALU activo, clave mala' => ['registrado', 'X-FICTICIA'],
];
$times = [];
$ldapCalls = [];
foreach ($cases as $label => [$uid, $password]) {
    $samples = [];
    for ($i = 0; $i < 7; $i++) {
        [$ms, $result, $calls] = attempt($app, $uid, $password);
        $samples[] = $ms;
        $ldapCalls[$label] = $calls;
    }
    $times[$label] = median($samples);
    printf("  %-32s %6.1f ms  llamadas LDAP: %d  (%s)\n", $label, $times[$label], $ldapCalls[$label], $result);
}

T::section('Resultado');
foreach (['uid inexistente', 'LDAP sin SIALU, clave mala', 'LDAP sin SIALU, clave buena', 'SIALU bloqueado, clave mala', 'SIALU bloqueado, clave buena'] as $label) {
    T::ok($ldapCalls[$label] === 0, "$label: no contacta LDAP (ni valida la contraseña ni suma fallos en el directorio)");
}
$noSialu = array_intersect_key($times, array_flip(['uid inexistente', 'LDAP sin SIALU, clave mala', 'LDAP sin SIALU, clave buena', 'SIALU bloqueado, clave mala', 'SIALU bloqueado, clave buena']));
T::ok(max($noSialu) - min($noSialu) < 15, sprintf('sin usuario SIALU activo los tiempos son equivalentes (dispersión %.1f ms < 15 ms)', max($noSialu) - min($noSialu)));
T::ok(abs($times['LDAP sin SIALU, clave buena'] - $times['LDAP sin SIALU, clave mala']) < 15, 'la clave correcta de una cuenta del directorio ya no se distingue');
T::ok($ldapCalls['SIALU activo, clave mala'] === 1, 'un usuario SIALU activo sí se valida contra LDAP');
