<?php

// Comandos propios: cada módulo los guarda en app/Modulos/<Módulo>/Comandos (registrados en bootstrap/app.php).

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// Laravel 12 imprime "DONE" aunque un trabajo termine con código distinto de 0 (Task::render no reconoce
// el false que devuelve ScheduleRunCommand). Esta marca en stderr es la que el servicio registra como error;
// la excepción completa ya queda en laravel.log.
Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $failed) {
    fwrite(STDERR, 'SIALU-SCHEDULE-FAIL '.$failed->task->getSummaryForDisplay().' (código '.($failed->task->exitCode ?? '?').')'.PHP_EOL);
});

// Programador de Laravel. Lo ejecuta cada minuto el servicio de Windows SialuScheduler
// (scripts/windows-service). Orion estado de nodos, Orion eventos DOWN/UP y Palo Alto THREAT.
// Palo Alto TRAFFIC no se programa.

// Valor numérico de sialu.schedule.{$job}.{$key}; fuera de rango se registra y se usa $default.
// No se lanza excepción: rompería todos los comandos artisan, no solo el programador.
$limit = function (string $job, string $key, int $default, int $min, int $max): int {
    $value = (int) (config("sialu.schedule.{$job}.{$key}") ?? $default);
    if ($value < $min || $value > $max) {
        Log::warning(strtoupper("{$job}_SCHEDULE_{$key}")." fuera de {$min}-{$max}; se usa {$default}.", ['valor' => $value]);

        return $default;
    }

    return $value;
};
$lockMinutes = $limit('orion_status', 'lock_minutes', 10, 1, 60);

// Cada 5 minutos, menor que ORION_STATUS_MAX_AGE_MINUTES (15). Sin ejecuciones simultáneas: si la
// anterior sigue en curso esta se omite; si un proceso muere, el bloqueo caduca a los $lockMinutes.
Schedule::command('sialu:orion-status --persist')
    ->name('sialu-orion-status')
    ->description('Orion: instantánea de estado de nodos')
    ->everyFiveMinutes()
    ->withoutOverlapping($lockMinutes)
    ->when(fn () => (bool) config('sialu.schedule.orion_status.enabled'))
    // Salida del comando (instantánea o motivo del fallo). Si termina con error, schedule:run ya registra
    // la excepción en laravel.log e imprime FAIL, que el servicio SialuScheduler anota como error.
    ->appendOutputTo(storage_path('logs/orion-status-schedule.log'));

// Orion.Events DOWN/UP (movdEventos y movdDisponibilidad): continúa el cursor existente, nunca --since.
// Cada 5 minutos; 500 × 20 = 10 000 eventos por ejecución, suficiente para alcanzar un retraso de días
// (≈ 25 eventos/día medidos el 2026-11-11). Cada lectura completa guarda read_until en el cursor, que es
// lo que el tablero usa para presentar la actividad como actual (ORION_EVENTS_MAX_AGE_MINUTES).
$orionEventsLock = $limit('orion_events', 'lock_minutes', 10, 1, 60);
Schedule::command('sialu:sync orion --persist --page-size=500 --max-pages=20')
    ->name('sialu-orion-events')
    ->description('Orion: eventos DOWN/UP de nodos')
    ->everyFiveMinutes()
    ->withoutOverlapping($orionEventsLock)
    ->when(fn () => (bool) config('sialu.schedule.orion_events.enabled'))
    ->appendOutputTo(storage_path('logs/orion-events-schedule.log'));

// Palo Alto THREAT: continúa el cursor existente (sin --since; si no hubiera cursor el comando falla en lugar
// de crear uno). Cada 5 minutos y hasta page_size × max_pages filas por ejecución (500 × 20 = 10 000),
// para alcanzar el retraso acumulado tras una interrupción. Si el límite se alcanza, la ventana queda
// congelada en el cursor y la siguiente ejecución continúa donde quedó.
// Sin ejecuciones simultáneas: mutex de Laravel y, además, el flock no bloqueante del cursor
// (una ejecución manual concurrente hace fallar a la programada, y queda registrada como FAIL).
$threatLock = $limit('paloalto_threat', 'lock_minutes', 30, 1, 60);
$threatPageSize = $limit('paloalto_threat', 'page_size', 500, 1, 5000);
$threatMaxPages = $limit('paloalto_threat', 'max_pages', 20, 1, 1000);

Schedule::command("sialu:sync paloalto-threat --persist --page-size={$threatPageSize} --max-pages={$threatMaxPages}")
    ->name('sialu-paloalto-threat')
    ->description('Palo Alto: amenazas (THREAT)')
    ->everyFiveMinutes()
    ->withoutOverlapping($threatLock)
    ->when(fn () => (bool) config('sialu.schedule.paloalto_threat.enabled'))
    ->appendOutputTo(storage_path('logs/paloalto-threat-schedule.log'));

// Reporte mensual de disponibilidad (Orion.ResponseTime, SWQL). Las solicitudes se atienden aquí, una a la vez (unos
// segundos por mes). Los cálculos cuyo proceso muere se cierran como FALLIDA tras 10 min sin latido.
Schedule::command('sialu:orion-monthly-capture --process')
    ->name('sialu-orion-monthly-process')
    ->description('Orion: atender cálculos mensuales de disponibilidad')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->when(fn () => (bool) config('sialu.schedule.orion_monthly.enabled'))
    ->appendOutputTo(storage_path('logs/orion-monthly-schedule.log'));
// --ensure solicita el mes cerrado más antiguo (desde ORION_MONTHLY_FIRST_MONTH) sin cálculo del mes completo; el mes
// recién terminado, a partir de ORION_MONTHLY_CAPTURE_START_AT (hora de Orion) del día 1. Tras un fallo espera 30 min.
// --ensure-current deja un cálculo provisional del mes en curso por día.
Schedule::command('sialu:orion-monthly-capture --ensure')
    ->name('sialu-orion-monthly-ensure')
    ->description('Orion: asegurar el cálculo de los meses cerrados')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->when(fn () => (bool) config('sialu.schedule.orion_monthly.enabled'))
    ->appendOutputTo(storage_path('logs/orion-monthly-schedule.log'));
Schedule::command('sialu:orion-monthly-capture --ensure-current')
    ->name('sialu-orion-monthly-current')
    ->description('Orion: actualizar la vista provisional del mes actual')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->when(fn () => (bool) config('sialu.schedule.orion_monthly.enabled'))
    ->appendOutputTo(storage_path('logs/orion-monthly-schedule.log'));

// Correos de caída y recuperación de circuitos (App\Modulos\CorreosCircuitos). Es un proceso aparte que solo LEE lo que
// la ingesta de Orion dejó en movdDisponibilidad: si falla o el correo no responde, la ingesta no se entera.
// notify cada minuto (detecta intervalos abiertos/cerrados y envía); inbox cada 5 minutos (IMAP, solo lectura).
// Además de CIRCUIT_MAIL_SCHEDULE_ENABLED, cada comando respeta CIRCUIT_MAIL_ENABLED, _SEND_ENABLED e _INBOX_ENABLED.
Schedule::command('sialu:circuit-mail:notify')
    ->name('sialu-circuit-mail-notify')
    ->description('Circuitos: avisos de caída y recuperación')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->when(fn () => (bool) config('sialu.schedule.circuit_mail.enabled'))
    ->appendOutputTo(storage_path('logs/circuit-mail-schedule.log'));
Schedule::command('sialu:circuit-mail:inbox')
    ->name('sialu-circuit-mail-inbox')
    ->description('Circuitos: respuestas recibidas por IMAP')
    ->everyFiveMinutes()
    ->withoutOverlapping(15)
    ->when(fn () => (bool) config('sialu.schedule.circuit_mail.enabled') && (bool) config('sialu.circuit_mail.inbox_enabled'))
    ->appendOutputTo(storage_path('logs/circuit-mail-schedule.log'));
