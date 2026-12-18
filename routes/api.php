<?php

use App\Modulos\Autenticacion\AutenticacionController;
use App\Modulos\Catalogos\Usuarios\PermisoController;
use App\Modulos\Catalogos\Usuarios\TipoUsuarioController;
use App\Modulos\Catalogos\Usuarios\TipoUsuarioPermisoController;
use App\Modulos\Catalogos\Usuarios\UsuarioLdapController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', function () {
        return response()->json([
            'application' => 'SIALU API',
            'status' => 'ok',
        ]);
    })->name('api.v1.health');

    // Laravel sessions and CSRF protection preserve Login's browser authentication model.
    Route::middleware('web')->name('api.v1.')->group(function (): void {
        Route::get('/csrf-token', [AutenticacionController::class, 'csrf'])->name('csrf');
        Route::post('/login', [AutenticacionController::class, 'login'])->name('login');

        Route::middleware ('sialu.auth')->group(function (): void {
            Route::post('/logout', [AutenticacionController::class, 'logout'])->name('logout');
            Route::get('/me', [AutenticacionController::class, 'me'])->name('me');

            // Consulta (solo lectura): ADMINISTRADOR, o LECTURA con el permiso USUARIO_LECTURA vigente.
            // Aquí solo van rutas GET; cualquier escritura o administración pertenece al grupo de ADMINISTRADOR.
            Route::middleware('sialu.read')->group(function (): void {
                // throttle:sialu-consultas (AppServiceProvider): consultas costosas, límite por usuario (la API atiende de una en una).
                Route::get('/monitoreo/disponibilidad/nodos/orion', [\App\Modulos\Monitoreo\Disponibilidad\NodosOrionController::class, 'index'])->name('monitoreo.disponibilidad.nodos.orion')->middleware('throttle:sialu-consultas');
                // Reporte mensual (Orion.ResponseTime): un reporte por mes leído de cálculos guardados. Los cálculos los
                // solicita y ejecuta el programador (o `sialu:orion-monthly-capture`), no la API.
                Route::prefix('/monitoreo/disponibilidad/reporte-mensual')->name('monitoreo.disponibilidad.mensual.')->group(function (): void {
                    Route::get('/meses', [\App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\ReporteMensualController::class, 'months'])->name('meses');
                    Route::get('/meses/{mes}', [\App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\ReporteMensualController::class, 'month'])->name('mes');
                    Route::get('/meses/{mes}/pdf', [\App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\ReporteMensualController::class, 'pdf'])->name('mes.pdf');
                });
                Route::get('/monitoreo/amenazas/severidad', [\App\Modulos\Monitoreo\Amenazas\SeveridadAmenazasController::class, 'show'])->name('monitoreo.amenazas.severidad')->middleware('throttle:sialu-consultas');
                Route::get('/monitoreo/amenazas/detalle', [\App\Modulos\Monitoreo\Amenazas\SeveridadAmenazasController::class, 'threats'])->name('monitoreo.amenazas.detalle')->middleware('throttle:sialu-consultas');
                Route::get('/monitoreo/amenazas/ficha', [\App\Modulos\Monitoreo\Amenazas\SeveridadAmenazasController::class, 'profile'])->name('monitoreo.amenazas.ficha')->middleware('throttle:sialu-consultas');
                Route::get('/fuentes-navegacion', [\App\Modulos\Catalogos\Fuentes\FuenteController::class, 'navigation'])->name('fuentes.navigation');
                Route::get('/catalogos/fuentes/{id}/icono', [\App\Modulos\Catalogos\Fuentes\FuenteController::class, 'showIcon'])->whereNumber('id')->name('catalogos.fuentes.icono.show');
                Route::get('/consultas/eventos', [\App\Modulos\Consultas\Eventos\ConsultaEventosController::class, 'index'])->name('consultas.eventos')->middleware('throttle:sialu-consultas');
            });

            Route::get('/integraciones/{adapter}/estado', [\App\Modulos\Integraciones\Cobertura\EstadoIntegracionController::class, 'show'])->middleware('sialu.role:ADMINISTRADOR');
            Route::get('/integraciones/{adapter}/cobertura', [\App\Modulos\Integraciones\Cobertura\CoberturaIngestaController::class, 'show'])->whereIn('adapter', ['orion', 'paloalto'])->middleware('sialu.role:ADMINISTRADOR');
            Route::get('/usuarios-ldap/consultar', [UsuarioLdapController::class, 'consultar'])
                ->middleware(['sialu.role:ADMINISTRADOR', 'sialu.permission:USUARIO_LDAP_CONSULTAR'])->name('usuarios-ldap.consultar');

            Route::prefix('catalogos')->name('catalogos.')->middleware('sialu.role:ADMINISTRADOR')->group(function (): void {
                foreach (['asignaciones-ip','identificadores-activo'] as $identity) {
                    $controller=\App\Modulos\Catalogos\Activos\IdentidadesRedController::class;
                    Route::get('/'.$identity,[$controller,'index'])->defaults('identity',$identity);
                    Route::post('/'.$identity,[$controller,'store'])->defaults('identity',$identity);
                    Route::put('/'.$identity.'/{id}',[$controller,'update'])->whereNumber('id')->defaults('identity',$identity);
                }
                Route::get('/ubicaciones', [\App\Modulos\Catalogos\Ubicaciones\UbicacionesController::class, 'index'])->name('ubicaciones.index');
                Route::get('/ubicaciones/activos', [\App\Modulos\Catalogos\Ubicaciones\UbicacionesController::class, 'assets'])->name('ubicaciones.assets');
                Route::get('/equivalencias-acciones', [\App\Modulos\Catalogos\EquivalenciasAcciones\EquivalenciasAccionesController::class, 'index']);
                Route::put('/equivalencias-acciones/{id}', [\App\Modulos\Catalogos\EquivalenciasAcciones\EquivalenciasAccionesController::class, 'update'])->whereNumber('id');
                // Circuitos Orion: alta (circuito y NodeID 
                // en una transacción), actualización (incluye su NodeID, de cualquier área y grupo)
                // baja lógica, reactivación y eliminación permanente con sus asociaciones de nodo (sin baja del proveedor).
                // Medios de contacto del proveedor: alta, actualización, baja lógica y reactivación del contacto completo.
                Route::prefix('/circuitos-bestel')->name('circuitos-bestel.')->group(function (): void {
                    $circuits = \App\Modulos\Catalogos\Circuitos\CircuitosController::class;
                    Route::get('/', [$circuits, 'index'])->name('index');
                    Route::get('/nodos', [$circuits, 'nodes'])->name('nodos');
                    Route::post('/', [$circuits, 'createCircuit'])->name('store');
                    Route::put('/{id}', [$circuits, 'updateCircuit'])->whereNumber('id')->name('update');
                    Route::post('/{id}/desactivar', [$circuits, 'deactivateCircuit'])->whereNumber('id')->name('deactivate');
                    Route::post('/{id}/reactivar', [$circuits, 'reactivateCircuit'])->whereNumber('id')->name('reactivate');
                    Route::delete('/{id}', [$circuits, 'deleteCircuit'])->whereNumber('id')->name('destroy');
                    Route::post('/contactos', [$circuits, 'createContact'])->name('contactos.store');
                    Route::put('/contactos/{id}', [$circuits, 'updateContact'])->whereNumber('id')->name('contactos.update');
                    Route::post('/contactos/{id}/desactivar', [$circuits, 'deactivateContact'])->whereNumber('id')->name('contactos.deactivate');
                    Route::post('/contactos/{id}/reactivar', [$circuits, 'reactivateContact'])->whereNumber('id')->name('contactos.reactivate');
                });
                foreach (array_keys(config('reference_catalogs')) as $reference) {
                    $controller = \App\Modulos\Catalogos\Referencias\CatalogosReferenciaController::class;
                    Route::get('/'.$reference, [$controller, 'index'])->defaults('reference', $reference)->name($reference.'.index');
                    if ($reference !== 'severidad') Route::post('/'.$reference, [$controller, 'store'])->defaults('reference', $reference)->name($reference.'.store');
                    Route::get('/'.$reference.'/{id}', [$controller, 'show'])->whereNumber('id')->defaults('reference', $reference)->name($reference.'.show');
                    Route::put('/'.$reference.'/{id}', [$controller, 'update'])->whereNumber('id')->defaults('reference', $reference)->name($reference.'.update');
                    if ($reference !== 'severidad') {
                        Route::post('/'.$reference.'/{id}/activar', [$controller, 'activate'])->whereNumber('id')->defaults('reference', $reference)->name($reference.'.activate');
                        Route::post('/'.$reference.'/{id}/desactivar', [$controller, 'deactivate'])->whereNumber('id')->defaults('reference', $reference)->name($reference.'.deactivate');
                    }
                }
                $campus = \App\Modulos\Catalogos\Ubicaciones\CampusController::class;
                Route::get('/campus', [$campus, 'index'])->name('campus.index');
                Route::post('/campus', [$campus, 'store'])->name('campus.store');
                Route::get('/campus/{id}', [$campus, 'show'])->whereNumber('id')->name('campus.show');
                Route::put('/campus/{id}', [$campus, 'update'])->whereNumber('id')->name('campus.update');
                Route::post('/campus/{id}/activar', [$campus, 'activate'])->whereNumber('id')->name('campus.activate');
                Route::post('/campus/{id}/desactivar', [$campus, 'deactivate'])->whereNumber('id')->name('campus.deactivate');
                $fuentes = \App\Modulos\Catalogos\Fuentes\FuenteController::class;
                Route::get('/fuentes', [$fuentes, 'index'])->name('fuentes.index');
                Route::post('/fuentes', [$fuentes, 'store'])->name('fuentes.store');
                Route::get('/fuentes/{id}', [$fuentes, 'show'])->whereNumber('id')->name('fuentes.show');
                Route::put('/fuentes/{id}', [$fuentes, 'update'])->whereNumber('id')->name('fuentes.update');
                Route::post('/fuentes/{id}/icono', [$fuentes, 'uploadIcon'])->whereNumber('id')->name('fuentes.icono.upload');
                Route::get('/tipos-usuarios/vigentes', [TipoUsuarioController::class, 'active'])->name('tipos-usuarios.vigentes');
                Route::get('/permisos/vigentes', [PermisoController::class, 'active'])->name('permisos.vigentes');
                foreach ([
                    'tipos-usuarios' => TipoUsuarioController::class,
                    'permisos' => PermisoController::class,
                    'tipos-usuarios-permisos' => TipoUsuarioPermisoController::class,
                ] as $path => $controller) {
                    Route::get('/'.$path, [$controller, 'index'])->name($path.'.index');
                    Route::get('/'.$path.'/{id}', [$controller, 'show'])->whereNumber('id')->name($path.'.show');
                    Route::put('/'.$path.'/{id}', [$controller, 'update'])->whereNumber('id')->name($path.'.update');
                    Route::post('/'.$path.'/{id}/activar', [$controller, 'activate'])->whereNumber('id')->name($path.'.activate');
                    Route::post('/'.$path.'/{id}/desactivar', [$controller, 'deactivate'])->whereNumber('id')->name($path.'.deactivate');
                }
            });
        });
    });
});
