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
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Traces must never carry argument values (passwords, tokens, IMAP commands), whatever php.ini says.
// #[\SensitiveParameter] on the credential parameters is the second layer.
ini_set('zend.exception_ignore_args', '1');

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
        // A rejected login (wrong password, unknown or blocked user, missing group) is a normal outcome, already
        // recorded without secrets by Bitacora; reporting it would only add a stack trace of the login call chain.
        // Infrastructure failures (SERVICE_UNAVAILABLE) are still reported.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof AutenticacionException
            && $e->reason() !== AutenticacionException::SERVICE_UNAVAILABLE);
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $exception): bool {
            return $request->is('api', 'api/*') || $request->expectsJson();
        });
        $exceptions->render(function (AutenticacionException $exception, Request $request) {
            if ($request->is('api/*')) {
                $status = match ($exception->reason()) {
                    AutenticacionException::SERVICE_UNAVAILABLE => 503,
                    default => 401,
                };

                $message = $status === 401
                    ? 'Usuario o contraseña incorrectos.'
                    : $exception->userMessage();

                return response()->json(['message' => $message], $status);
            }
        });
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage() ?: 'Solicitud no válida.'], $exception->getStatusCode(), $exception->getHeaders());
            }
        });
        // HttpResponseException (a RuntimeException) carries a response already built, e.g. a 429 from a named rate
        // limiter: it must not become a generic 503.
        $exceptions->render(function (RuntimeException $exception, Request $request) {
            if ($exception instanceof HttpResponseException) {
                return $exception->getResponse();
            }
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
