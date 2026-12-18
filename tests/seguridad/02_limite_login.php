<?php

/**
 * Login attempt limits when every request arrives as 127.0.0.1 (LimiteIntentosLogin, device-cookie pattern).
 */

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Modulos\Autenticacion\LimiteIntentosLogin;

const OK_PW = 'CLAVE-FICTICIA-VICTIMA';

function world(): void
{
    resetWorld();
    FakeDirectory::$instance->users = ['victima' => ['password' => OK_PW, 'group' => true], 'otra' => ['password' => 'CLAVE-FICTICIA-OTRA', 'group' => true]];
    FakeBaseDatos::$instance->addUser('victima', 1, 'ADMINISTRADOR');
    FakeBaseDatos::$instance->addUser('otra', 2, 'ADMINISTRADOR');
}

/** Browser that already signed in as $uid once: keeps only the device cookie (session closed). */
function knownBrowser(string $uid, string $password): CookieJar
{
    $jar = new CookieJar;
    $response = login($uid, $password, $jar);
    T::ok($response->getStatusCode() === 200, "inicio de sesión inicial de $uid → 200");
    $jar->cookies = array_intersect_key($jar->cookies, [LimiteIntentosLogin::COOKIE => true]);

    return $jar;
}

T::section('Comportamiento normal y cookie de dispositivo');
world();
$jar = new CookieJar;
$response = login('victima', OK_PW, $jar);
T::ok($response->getStatusCode() === 200, 'login correcto → 200');
$cookie = null;
foreach ($response->headers->getCookies() as $c) {
    if ($c->getName() === LimiteIntentosLogin::COOKIE) {
        $cookie = $c;
    }
}
T::ok($cookie !== null, 'el login correcto entrega la cookie de dispositivo');
T::ok($cookie?->isHttpOnly() && strtolower((string) $cookie?->getSameSite()) === 'strict' && $cookie?->getPath() === '/api/v1/login',
    'cookie HttpOnly, SameSite=Strict y limitada a /api/v1/login');
T::ok($cookie !== null && ! str_contains((string) $cookie->getValue(), 'victima'), 'el contenido de la cookie va cifrado');
T::ok(T::http('GET', '/api/v1/me', [], $jar)->getStatusCode() === 200, 'la sesión creada funciona (/me → 200)');

T::section('Ataque global: 30 fallos con uids distintos desde un navegador sin cookie');
world();
$victimBrowser = knownBrowser('victima', OK_PW);
for ($i = 1; $i <= 30; $i++) {
    login("intruso$i", 'X-FICTICIA');
}
$blocked = login('otra', 'CLAVE-FICTICIA-OTRA');
T::ok($blocked->getStatusCode() === 429 && (int) $blocked->headers->get('Retry-After') > 0,
    'un navegador sin cookie queda frenado (429 con Retry-After): límite contra rociado de contraseñas');
T::ok(login('victima', OK_PW, $victimBrowser)->getStatusCode() === 200, 'el usuario desde su navegador conocido entra igual (sin bloqueo global)');

T::section('Ataque dirigido: 5 fallos contra el uid de la víctima');
world();
$victimBrowser = knownBrowser('victima', OK_PW);
for ($i = 1; $i <= 5; $i++) {
    T::ok(login('victima', 'X-FICTICIA')->getStatusCode() === 401, "intento $i del atacante → 401");
}
T::ok(login('victima', OK_PW)->getStatusCode() === 429, 'sin cookie, el uid queda frenado incluso con la clave correcta (la adivinación se detiene)');
T::ok(login('victima', OK_PW, $victimBrowser)->getStatusCode() === 200, 'la víctima desde su navegador conocido no queda bloqueada');

T::section('Fallos en el propio navegador conocido');
world();
$victimBrowser = knownBrowser('victima', OK_PW);
for ($i = 1; $i <= 5; $i++) {
    login('victima', 'X-FICTICIA', $victimBrowser);
}
T::ok(login('victima', OK_PW, $victimBrowser)->getStatusCode() === 429, 'el navegador conocido también tiene límite (5 fallos)');
T::ok(login('otra', 'CLAVE-FICTICIA-OTRA')->getStatusCode() === 200, 'otro usuario no se ve afectado');

T::section('Cookie manipulada o de otro uid');
world();
$otherBrowser = knownBrowser('otra', 'CLAVE-FICTICIA-OTRA');
for ($i = 1; $i <= 5; $i++) {
    login('victima', 'X-FICTICIA');
}
T::ok(login('victima', OK_PW, $otherBrowser)->getStatusCode() === 429, 'la cookie de otro uid no da confianza para la víctima');
$forged = new CookieJar;
$forged->cookies[LimiteIntentosLogin::COOKIE] = ['value' => json_encode(['victima' => str_repeat('a', 64)]), 'path' => '/api/v1/login'];
T::ok(login('victima', OK_PW, $forged)->getStatusCode() === 429, 'una cookie sin cifrar (falsificada) se ignora');

T::section('Fallos de infraestructura no consumen intentos');
world();
FakeDirectory::$instance->down = true;
for ($i = 1; $i <= 8; $i++) {
    login('victima', OK_PW);
}
FakeDirectory::$instance->down = false;
T::ok(login('victima', OK_PW)->getStatusCode() === 200, 'tras 8 respuestas 503 el usuario sigue pudiendo entrar');

T::section('Un login correcto libera solo su propio contador');
world();
for ($i = 1; $i <= 4; $i++) {
    login('victima', 'X-FICTICIA');
}
T::ok(login('victima', OK_PW)->getStatusCode() === 200, 'con 4 fallos previos, la clave correcta entra');
for ($i = 1; $i <= 4; $i++) {
    login('victima', 'X-FICTICIA');
}
T::ok(login('victima', 'X-FICTICIA')->getStatusCode() === 401, 'el contador se reinició tras el éxito (quinto fallo → 401, no 429)');
