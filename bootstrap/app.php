<?php

use App\Modulos\Autenticacion\AutenticacionException;
use App\Modulos\Autenticacion\Middleware\AutenticarSesion;
use App\Modulos\Autenticacion\Middleware\RequiereLectura;
use App\Modulos\Autenticacion\Middleware\RequierePermiso;
use App\Modulos\Autenticacion\Middleware\RequiereRol;
use App\Modulos\Compartido\EncabezadosSeguridad;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Comandos propios: cada módulo de app/Modulos guarda los suyos en su carpeta Comandos.
    ->withCommands([
        __DIR__.'/../app/Modulos/Compartido/Comandos',
        __DIR__.'/../app/Modulos/Integraciones/Ingesta/Comandos',
        __DIR__.'/../app/Modulos/Integraciones/Orion/Comandos',
        __DIR__.'/../app/Modulos/Monitoreo/Disponibilidad/Comandos',
        __DIR__.'/../app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/Comandos',
        __DIR__.'/../app/Modulos/CorreosCircuitos/Comandos',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'sialu.auth' => AutenticarSesion::class,
            'sialu.role' => RequiereRol::class,
            'sialu.permission' => RequierePermiso::class,
            'sialu.read' => RequiereLectura::class,
        ]);
        $middleware->append(EncabezadosSeguridad::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $exception): bool {
            return $request->is('api', 'api/*') || $request->expectsJson();
        });
        $exceptions->render(function (AutenticacionException $exception, Request $request) {
            if ($request->is('api/*')) {
                $status = match ($exception->reason()) {
                    AutenticacionException::SERVICE_UNAVAILABLE => 503,
                    AutenticacionException::INVALID_CREDENTIALS => 401,
                    default => 403,
                };

                return response()->json(['message' => $exception->userMessage()], $status);
            }
        });
        $exceptions->render(function (InvalidArgumentException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }
        });
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage() ?: 'Solicitud no válida.'], $exception->getStatusCode(), $exception->getHeaders());
            }
        });
        $exceptions->render(function (RuntimeException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'No fue posible completar la operación. Intente nuevamente.'], 503);
            }
        });
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($request->is('api/*') && ! $exception instanceof ValidationException) {
                return response()->json(['message' => 'Ocurrió un error al procesar la solicitud.'], 500);
            }
        });
        $exceptions->respond(function (Response $response) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        });
    })->create();
