<?php

/** Prueba de baja y reactivación del contacto completo; todos los cambios se revierten. */

use App\Http\Controllers\Catalogos\OrionCircuitsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = DB::connection('sqlsrv');
$controller = app(OrionCircuitsController::class);
$catalog = fn (): array => $controller->index()->getData(true)['data'];
$provider = array_values(array_filter($catalog()['proveedores'], fn (array $row) => $row['vigente']))[0] ?? null;
if (! $provider) throw new RuntimeException('Se necesita un proveedor vigente para la prueba.');
$name = 'Prueba reactivación '.bin2hex(random_bytes(6));
$rows = fn (): array => array_values(array_filter($catalog()['contactos'], fn (array $row) => $row['proveedor_id'] === $provider['id'] && $row['nombre'] === $name));
$assert = function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$db->beginTransaction();
try {
    $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
        'proveedor_id' => $provider['id'], 'nombre' => $name,
        'medios' => [
            ['tipo' => 'TELEFONO', 'valor' => '6141234567'],
            ['tipo' => 'CORREO', 'valor' => 'reactivacion@example.com'],
        ],
    ]));
    $controller->createContact($request);
    $created = $rows();
    $assert(count($created) === 2 && count(array_filter($created, fn ($row) => $row['vigente'])) === 2, 'Alta incompleta.');

    $controller->deactivateContact($created[0]['id']);
    $inactive = $rows();
    $assert(count($inactive) === 2 && count(array_filter($inactive, fn ($row) => $row['vigente'])) === 0, 'La baja no afectó ambos medios.');

    $controller->reactivateContact($created[1]['id']);
    $restored = $rows();
    $assert(count($restored) === 2 && count(array_filter($restored, fn ($row) => $row['vigente'])) === 2, 'La reactivación no restauró ambos medios.');
    $assert(array_column($created, 'id') === array_column($restored, 'id'), 'La reactivación creó filas nuevas.');
    try {
        $controller->reactivateContact($created[0]['id']);
        throw new RuntimeException('Se permitió reactivar un contacto ya activo.');
    } catch (HttpException $e) {
        $assert($e->getStatusCode() === 409, 'Respuesta inesperada al repetir la reactivación.');
    }
    echo "Reactivación del contacto completo: OK\n";
} finally {
    $db->rollBack();
}
$assert($rows() === [], 'La prueba dejó datos en la base.');
echo "ROLLBACK: OK\n";
