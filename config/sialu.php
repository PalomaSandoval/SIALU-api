<?php

return [
    'libreoffice_path' => env('SIALU_LIBREOFFICE_PATH'),
    'persistence_enabled' => env('SIALU_PERSISTENCE_ENABLED', false),
    'staging' => ['disk' => 'ingestion'],
    'sources' => [
        'orion' => env('ORION_SOURCE_ID'),
        'paloalto' => env('PALOALTO_SOURCE_ID'),
    ],
    'paloalto' => ['timezone' => env('PALOALTO_TIMEZONE')],
    // Severity comes only from triggered Orion alerts. Re-read this many minutes of AlertHistory before the cursor.
    // Orion.Nodes.Status snapshots older than status_retention_days are purged.
    'orion' => ['alert_history_overlap_minutes' => (int) env('ORION_ALERT_HISTORY_OVERLAP_MINUTES', 60),
        'status_retention_days' => (int) env('ORION_STATUS_RETENTION_DAYS', 7),
        // Orion local time offset, used only until a monthly calculation has measured it on Orion's clock.
        'utc_offset_minutes' => (int) env('ORION_UTC_OFFSET_MINUTES', -360)],
    // Laravel Scheduler (routes/console.php), run every minute by the SialuScheduler Windows service.
    // Each job is off unless enabled in .env; lock_minutes is how long a crashed run blocks the next one.
    'schedule' => [
        'orion_status' => [
            'enabled' => (bool) env('ORION_STATUS_SCHEDULE_ENABLED', false),
            'lock_minutes' => (int) env('ORION_STATUS_SCHEDULE_LOCK_MINUTES', 10),
        ],
        // `sialu:sync orion --persist` (Orion.Events DOWN/UP), existing cursor only.
        'orion_events' => [
            'enabled' => (bool) env('ORION_EVENTS_SCHEDULE_ENABLED', false),
            'lock_minutes' => (int) env('ORION_EVENTS_SCHEDULE_LOCK_MINUTES', 10),
        ],
        // Only `sialu:sync paloalto-threat --persist` (existing cursor, never --since). TRAFFIC is
        // deliberately not scheduled. Each run reads at most page_size × max_pages rows.
        'paloalto_threat' => [
            'enabled' => (bool) env('PALOALTO_THREAT_SCHEDULE_ENABLED', false),
            'lock_minutes' => (int) env('PALOALTO_THREAT_SCHEDULE_LOCK_MINUTES', 30),
            'page_size' => (int) env('PALOALTO_THREAT_SCHEDULE_PAGE_SIZE', 500),
            'max_pages' => (int) env('PALOALTO_THREAT_SCHEDULE_MAX_PAGES', 20),
        ],
        // Monthly availability report (Orion.ResponseTime): every minute the pending calculation requests are run;
        // every 5 minutes the oldest closed month (from first_month) without a whole-month calculation is requested
        // (the month just ended from start_at, Orion local time, on day 1 of the next month) and one provisional
        // calculation of the current month per day.
        // sialu:circuit-mail:notify (cada minuto) y sialu:circuit-mail:inbox (cada 5 minutos). Además de esto,
        // cada comando respeta sialu.circuit_mail.enabled / send_enabled / inbox_enabled.
        'circuit_mail' => [
            'enabled' => (bool) env('CIRCUIT_MAIL_SCHEDULE_ENABLED', false),
        ],
        'orion_monthly' => [
            'enabled' => (bool) env('ORION_MONTHLY_CAPTURE_SCHEDULE_ENABLED', false),
            'start_at' => (string) env('ORION_MONTHLY_CAPTURE_START_AT', '02:00'),
            'first_month' => (string) env('ORION_MONTHLY_FIRST_MONTH', '2025-12'),
        ],
    ],
    // Correos de caída y recuperación de circuitos (App\Modulos\CorreosCircuitos, comandos sialu:circuit-mail:*).
    // Los destinatarios son cuentas internas configuradas en CIRCUIT_MAIL_TO, nunca contactos del proveedor.
    // Las credenciales no se repiten aquí: SMTP usa el mailer de Laravel (MAIL_*) e IMAP, si no se indican otras,
    // MAIL_USERNAME y MAIL_PASSWORD (en Google Workspace, una contraseña de aplicación).
    'circuit_mail' => [
        'enabled' => (bool) env('CIRCUIT_MAIL_ENABLED', false),
        'send_enabled' => (bool) env('CIRCUIT_MAIL_SEND_ENABLED', false),
        'inbox_enabled' => (bool) env('CIRCUIT_MAIL_INBOX_ENABLED', false),
        // Solo intervalos cuyo evento se procesó en SIALU desde este instante (UTC, ISO 8601). Obligatorio.
        'start_at' => env('CIRCUIT_MAIL_START_AT'),
        // Un DOWN procesado más de estos minutos después de ocurrir se trata como carga histórica (no se avisa).
        'max_event_lag_minutes' => (int) env('CIRCUIT_MAIL_MAX_EVENT_LAG_MINUTES', 60),
        // Proveedores (nombre exacto de catdProveedoresServicio, separados por coma). Vacío = todos los vigentes.
        'providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('CIRCUIT_MAIL_PROVIDERS', 'Bestel'))))),
        'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env('CIRCUIT_MAIL_TO', ''))))),
        'mailer' => env('CIRCUIT_MAIL_MAILER', env('MAIL_MAILER', 'smtp')),
        'from_address' => env('CIRCUIT_MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
        'from_name' => env('CIRCUIT_MAIL_FROM_NAME', env('MAIL_FROM_NAME', 'SIALU')),
        'smtp_timeout' => (int) env('CIRCUIT_MAIL_SMTP_TIMEOUT', 30),
        'timezone' => env('CIRCUIT_MAIL_TIMEZONE', env('APP_TIMEZONE', 'UTC')),
        'batch_size' => (int) env('CIRCUIT_MAIL_BATCH_SIZE', 50),
        'max_attempts' => (int) env('CIRCUIT_MAIL_MAX_ATTEMPTS', 6),
        // Espera antes de cada reintento, en minutos (el último valor se repite).
        'retry_minutes' => array_map('intval', explode(',', (string) env('CIRCUIT_MAIL_RETRY_MINUTES', '2,5,15,60,180'))),
        // Un envío que quedó ENVIANDO más de estos minutos (proceso interrumpido) pasa a INCIERTO.
        'stale_sending_minutes' => (int) env('CIRCUIT_MAIL_STALE_SENDING_MINUTES', 15),
        'imap' => [
            'host' => env('CIRCUIT_MAIL_IMAP_HOST', 'imap.gmail.com'),
            'port' => (int) env('CIRCUIT_MAIL_IMAP_PORT', 993),
            'encryption' => env('CIRCUIT_MAIL_IMAP_ENCRYPTION', 'ssl'), // ssl | starttls
            'username' => env('CIRCUIT_MAIL_IMAP_USERNAME', env('MAIL_USERNAME')),
            'password' => env('CIRCUIT_MAIL_IMAP_PASSWORD', env('MAIL_PASSWORD')),
            'folder' => env('CIRCUIT_MAIL_IMAP_FOLDER', 'INBOX'),
            'timeout' => (int) env('CIRCUIT_MAIL_IMAP_TIMEOUT', 30),
            'verify_peer' => (bool) env('CIRCUIT_MAIL_IMAP_VERIFY_PEER', true),
            'max_messages' => (int) env('CIRCUIT_MAIL_IMAP_MAX_MESSAGES', 50),
            // Mensajes más grandes se guardan sin FuenteCruda ni cuerpo completo (solo encabezados y Truncado = 1).
            'max_message_bytes' => (int) env('CIRCUIT_MAIL_IMAP_MAX_MESSAGE_BYTES', 10485760),
        ],
    ],
    // Coverage and freshness of ingestion (read-only views; see App\Modulos\Integraciones\Cobertura).
    // max_lag_minutes: a stream whose last successful query is older than this is shown as delayed.
    // observed_retention_days: retention SEEN in each source, approximate; only used to estimate what
    // probably can no longer be read. The real retention decides the exact boundary. Null = not observed.
    // late_margin_minutes: a continuous read must extend this far past a day to prove it had no events.
    // history_start: start of SIALU's history after a data reset (YYYY-MM-DD or ISO 8601, UTC). Lots, events,
    // cursor positions and gaps before it are ignored; until the first ingestion streams show "aún sin datos".
    'coverage' => [
        'history_start' => env('SIALU_HISTORY_START'),
        'max_lag_minutes' => [
            'orion' => (int) env('ORION_EVENTS_MAX_LAG_MINUTES', 360),
            'orion-alerts' => (int) env('ORION_ALERTS_MAX_LAG_MINUTES', 120),
            'paloalto' => (int) env('PALOALTO_MAX_LAG_MINUTES', 30),
        ],
        'observed_retention_days' => [
            'orion' => env('ORION_EVENTS_OBSERVED_RETENTION_DAYS', 30),
            'orion-alerts' => env('ORION_ALERTS_OBSERVED_RETENTION_DAYS', 3),
            'paloalto-threat' => env('PALOALTO_OBSERVED_RETENTION_DAYS'),
            'paloalto-traffic' => env('PALOALTO_OBSERVED_RETENTION_DAYS'),
        ],
        'late_margin_minutes' => (int) env('INGESTION_LATE_MARGIN_MINUTES', 60),
    ],
    'regenerate_interval' => (int) env('SESSION_REGENERATE_INTERVAL', 300),
    'procedures' => [
        'find_user' => env('DB_SP_FIND_USER', 'dbo.sp_catcUsuarios'),
        'sessions' => env('DB_SP_SESSIONS', 'dbo.sp_movcSesiones'),
    ],
    'session_actions' => [
        'create' => (int) env('DB_SP_SESSION_CREATE_ACTION', 1),
        'close' => (int) env('DB_SP_SESSION_CLOSE_ACTION', 6),
        'expire' => (int) env('DB_SP_SESSION_EXPIRE_ACTION', 7),
        'find' => (int) env('DB_SP_SESSION_FIND_ACTION', 5),
    ],
];
