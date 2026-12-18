<?php

/**
 * Passwords (or any prefix of them) never reach a stack trace or a log: login chain (controller → AutenticacionService
 * → LdapService) and IMAP (ClienteImap → CanalImap). Fictitious passwords only.
 */

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Modulos\Autenticacion\AutenticacionService;
use App\Modulos\Autenticacion\LdapService;
use App\Modulos\CorreosCircuitos\Imap\CanalImap;
use App\Modulos\CorreosCircuitos\Imap\CanalImapSocket;
use App\Modulos\CorreosCircuitos\Imap\ClienteImap;

const PW = 'PRUEBA-NO-REAL-9f3a7c';          // fictitious
const PW_PREFIX = 'PRUEBA-NO-REAL';          // what a 15-char truncated trace would show

function traceOf(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        $text = '';
        for ($x = $e; $x; $x = $x->getPrevious()) {
            $text .= get_class($x).': '.$x->getMessage()."\n".$x->getTraceAsString()."\n";
        }

        return $text;
    }

    return '';
}

resetWorld();

T::section('Capa 1: #[\SensitiveParameter] aun con zend.exception_ignore_args=Off (como php.ini de XAMPP)');
$app = T::boot();
ini_set('zend.exception_ignore_args', '0');
ini_set('zend.exception_string_param_max_len', '15');

$control = traceOf(function () {
    (function (string $sinAtributo) {
        throw new RuntimeException('x');
    })(PW);
});
T::ok(str_contains($control, PW_PREFIX), 'control: sin atributo y con ignore_args=Off la traza SÍ muestra la contraseña');

// Real LdapService against a closed local port with a fictitious configuration: never the real directory.
config(['ldap.uri' => 'ldap://127.0.0.1:1', 'ldap.base_dn' => 'dc=prueba,dc=invalid', 'ldap.readonly.dn' => 'cn=lector,dc=prueba,dc=invalid',
    'ldap.readonly.password' => 'LECTOR-FICTICIO', 'ldap.network_timeout' => 2, 'ldap.start_tls' => false]);
$trace = traceOf(fn () => $app->make(LdapService::class)->authenticate('usuarioprueba', PW));
T::ok($trace !== '', 'LdapService::authenticate falla contra el puerto cerrado');
T::ok(! str_contains($trace, PW_PREFIX), 'la traza de LdapService no contiene la contraseña');
T::ok(! str_contains($trace, 'LECTOR-FICTI'), 'la traza no contiene la contraseña de la cuenta de consultas');
T::ok(str_contains($trace, 'SensitiveParameterValue'), 'la contraseña aparece como SensitiveParameterValue');

FakeDirectory::$instance->users['usuarioprueba'] = ['password' => 'OTRA-FICTICIA', 'group' => true];
FakeBaseDatos::$instance->addUser('usuarioprueba', 1, 'ADMINISTRADOR');
$request = Illuminate\Http\Request::create('/api/v1/login', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
$request->setLaravelSession($app['session']->driver());
$app->instance('request', $request);
$trace = traceOf(fn () => $app->make(AutenticacionService::class)->login('usuarioprueba', PW));
T::ok(str_contains($trace, 'AutenticacionService->login') && ! str_contains($trace, PW_PREFIX),
    'AutenticacionService::login/authenticateLdap no exponen la contraseña');

// IMAP: AUTH=PLAIN with continuation, and LOGIN when AUTH=PLAIN is not offered.
final class CanalGuion implements CanalImap
{
    public array $written = [];

    public function __construct(private array $lines, private bool $failWrites = false) {}

    public function readLine(): string
    {
        return array_shift($this->lines) ?? throw new RuntimeException('fin del guion');
    }

    public function read(int $bytes): string
    {
        return '';
    }

    public function write(#[\SensitiveParameter] string $data): void
    {
        if ($this->failWrites && str_contains($data, 'LOGIN')) {
            throw new RuntimeException('escritura simulada fallida');
        }
        $this->written[] = $data;
    }

    public function enableTls(): void {}

    public function close(): void {}
}

$plain = new ClienteImap(new CanalGuion(['* CAPABILITY IMAP4rev1 AUTH=PLAIN', 'S0001 OK', '+ ', 'S0002 NO [AUTHENTICATIONFAILED] Invalid credentials']));
$plain->capability();
$trace = traceOf(fn () => $plain->authenticate('buzon@prueba.invalid', PW));
T::ok(str_contains($trace, 'AUTHENTICATIONFAILED') && ! str_contains($trace, PW_PREFIX), 'IMAP AUTH=PLAIN rechazado: la traza no contiene la contraseña');
T::ok(! str_contains($trace, substr(base64_encode("\0buzon@prueba.invalid\0".PW), 0, 15)), 'IMAP: la traza no contiene el token PLAIN');

$login = new ClienteImap(new CanalGuion(['* CAPABILITY IMAP4rev1', 'S0001 OK'], true));
$login->capability();
$trace = traceOf(fn () => $login->authenticate('b', PW));
T::ok(str_contains($trace, 'escritura simulada') && ! str_contains($trace, PW_PREFIX), 'IMAP LOGIN: el comando con la contraseña no aparece en la traza');

// Real CanalImapSocket::write over a stream that refuses writes.
$socket = (new ReflectionClass(CanalImapSocket::class))->newInstanceWithoutConstructor();
$prop = new ReflectionProperty(CanalImapSocket::class, 'socket');
$prop->setValue($socket, fopen('php://memory', 'r'));
$level = error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
$trace = traceOf(fn () => $socket->write('S0002 LOGIN "b" "'.PW."\"\r\n"));
error_reporting($level);
T::ok($trace !== '' && ! str_contains($trace, PW_PREFIX), 'CanalImapSocket::write no expone el comando');

T::section('Capa 2: la aplicación ignora los argumentos en las trazas');
resetWorld();
$app = T::boot();
T::ok(ini_get('zend.exception_ignore_args') === '1', 'bootstrap/app.php activa zend.exception_ignore_args');
$trace = traceOf(function () {
    (function (string $secreto) {
        throw new RuntimeException('x');
    })(PW);
});
T::ok(! str_contains($trace, PW_PREFIX), 'una función sin atributo tampoco muestra argumentos');

T::section('Flujo HTTP de login: rechazos normales sin traza; fallos de infraestructura sin contraseña');
resetWorld();
$dir = FakeDirectory::$instance;
$db = FakeBaseDatos::$instance;
$dir->users = [
    'adminprueba' => ['password' => 'CLAVE-ADMIN-FICTICIA', 'group' => true],
    'sinregistro' => ['password' => PW, 'group' => true],
    'singrupo' => ['password' => PW, 'group' => false],
    'bloqueado' => ['password' => PW, 'group' => true],
];
$db->addUser('adminprueba', 1, 'ADMINISTRADOR');
$db->addUser('singrupo', 2, 'ADMINISTRADOR');
$db->addUser('bloqueado', 3, 'ADMINISTRADOR', ['Bloqueado' => 1]);

$cases = [
    'contraseña incorrecta' => ['adminprueba', PW],
    'uid inexistente' => ['nadieprueba', PW],
    'LDAP válido sin registro SIALU' => ['sinregistro', PW],
    'fuera del grupo' => ['singrupo', PW],
    'bloqueado en SIALU' => ['bloqueado', PW],
];
foreach ($cases as $label => [$uid, $password]) {
    T::ok(login($uid, $password)->getStatusCode() === 401, "$label → 401");
}
$logs = T::logs();
T::ok(! str_contains($logs, PW_PREFIX), 'ningún registro contiene la contraseña');
T::ok(! str_contains($logs, 'AutenticacionException'), 'los rechazos normales no se reportan con traza');
T::ok(str_contains($logs, 'Credenciales LDAP') || str_contains($logs, 'Usuario LDAP no registrado') || str_contains($logs, 'bloqueado'),
    'Bitacora sigue registrando los rechazos (sin secretos)');

$dir->down = true;
$response = login('adminprueba', PW);
T::ok($response->getStatusCode() === 503, 'LDAP caído → 503');
$logs = T::logs();
T::ok(str_contains($logs, 'AutenticacionException'), 'el fallo de infraestructura sí se reporta');
T::ok(! str_contains($logs, PW_PREFIX), 'y su traza no contiene la contraseña');
