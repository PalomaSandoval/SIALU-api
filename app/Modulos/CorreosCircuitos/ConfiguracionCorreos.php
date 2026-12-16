<?php

namespace App\Modulos\CorreosCircuitos;

use Carbon\CarbonImmutable;
use RuntimeException;

/** Lectura validada de sialu.circuit_mail. Nunca devuelve credenciales en mensajes de error. */
final class ConfiguracionCorreos
{
    public function enabled(): bool
    {
        return (bool) config('sialu.circuit_mail.enabled');
    }

    public function sendEnabled(): bool
    {
        return (bool) config('sialu.circuit_mail.send_enabled');
    }

    public function inboxEnabled(): bool
    {
        return (bool) config('sialu.circuit_mail.inbox_enabled');
    }

    public function startAt(): CarbonImmutable
    {
        $value = config('sialu.circuit_mail.start_at');
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException('Configure CIRCUIT_MAIL_START_AT (UTC, ISO 8601): no se avisa de intervalos procesados antes.');
        }
        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            throw new RuntimeException('CIRCUIT_MAIL_START_AT no es una fecha válida.');
        }
    }

    public function maxEventLagMinutes(): int
    {
        return $this->int('max_event_lag_minutes', 60, 1, 10080);
    }

    /** @return list<string> */
    public function providers(): array
    {
        return array_values(array_filter((array) config('sialu.circuit_mail.providers', []), fn ($p) => is_string($p) && $p !== ''));
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $list = [];
        foreach ((array) config('sialu.circuit_mail.recipients', []) as $address) {
            $address = strtolower(trim((string) $address));
            if (! self::validAddress($address)) {
                throw new RuntimeException('CIRCUIT_MAIL_TO contiene una dirección inválida.');
            }
            $list[] = $address;
        }

        $list = array_values(array_unique($list));
        if ($list === []) {
            throw new RuntimeException('Configure CIRCUIT_MAIL_TO con al menos una cuenta interna.');
        }

        return $list;
    }

    public function allowsRecipient(?int $contactId, string $address): bool
    {
        return $contactId === null && in_array(strtolower(trim($address)), $this->recipients(), true);
    }

    public function mailer(): string
    {
        return (string) config('sialu.circuit_mail.mailer', 'smtp');
    }

    public function fromAddress(): string
    {
        $from = strtolower(trim((string) config('sialu.circuit_mail.from_address')));
        if (! self::validAddress($from)) {
            throw new RuntimeException('Configure MAIL_FROM_ADDRESS (o CIRCUIT_MAIL_FROM_ADDRESS) con una dirección válida.');
        }

        return $from;
    }

    public function fromName(): string
    {
        return (string) (config('sialu.circuit_mail.from_name') ?: 'SIALU');
    }

    public function smtpTimeout(): int
    {
        return $this->int('smtp_timeout', 30, 5, 300);
    }

    public function timezone(): string
    {
        $tz = (string) (config('sialu.circuit_mail.timezone') ?: 'UTC');
        try {
            new \DateTimeZone($tz);
        } catch (\Throwable) {
            throw new RuntimeException('CIRCUIT_MAIL_TIMEZONE no es una zona horaria válida.');
        }

        return $tz;
    }

    public function batchSize(): int
    {
        return $this->int('batch_size', 50, 1, 500);
    }

    public function maxAttempts(): int
    {
        return $this->int('max_attempts', 6, 1, 50);
    }

    /** Minutos de espera antes del reintento número $attempt (1 = primer reintento). */
    public function retryDelayMinutes(int $attempt): int
    {
        $list = array_values(array_filter((array) config('sialu.circuit_mail.retry_minutes', [5]), fn ($m) => (int) $m > 0));
        if ($list === []) {
            $list = [5];
        }

        return (int) $list[min(max($attempt, 1), count($list)) - 1];
    }

    public function staleSendingMinutes(): int
    {
        return $this->int('stale_sending_minutes', 15, 2, 1440);
    }

    /** @return array{host:string,port:int,encryption:string,username:string,password:string,folder:string,timeout:int,verify_peer:bool,max_messages:int,max_message_bytes:int} */
    public function imap(): array
    {
        $c = (array) config('sialu.circuit_mail.imap', []);
        $username = trim((string) ($c['username'] ?? ''));
        $password = (string) ($c['password'] ?? '');
        if ($username === '' || $password === '') {
            throw new RuntimeException('Faltan usuario o contraseña IMAP (CIRCUIT_MAIL_IMAP_* o MAIL_USERNAME / MAIL_PASSWORD).');
        }
        $encryption = strtolower((string) ($c['encryption'] ?? 'ssl'));
        if (! in_array($encryption, ['ssl', 'starttls'], true)) {
            throw new RuntimeException('CIRCUIT_MAIL_IMAP_ENCRYPTION debe ser ssl o starttls.');
        }

        return [
            'host' => (string) ($c['host'] ?? 'imap.gmail.com'),
            'port' => max(1, min(65535, (int) ($c['port'] ?? 993))),
            'encryption' => $encryption,
            'username' => $username,
            'password' => $password,
            'folder' => (string) (($c['folder'] ?? '') ?: 'INBOX'),
            'timeout' => max(5, min(300, (int) ($c['timeout'] ?? 30))),
            'verify_peer' => (bool) ($c['verify_peer'] ?? true),
            'max_messages' => max(1, min(1000, (int) ($c['max_messages'] ?? 50))),
            'max_message_bytes' => max(65536, min(52428800, (int) ($c['max_message_bytes'] ?? 10485760))),
        ];
    }

    public static function validAddress(string $address): bool
    {
        return $address !== '' && strlen($address) <= 320 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function int(string $key, int $default, int $min, int $max): int
    {
        $value = (int) (config("sialu.circuit_mail.{$key}") ?? $default);

        return ($value < $min || $value > $max) ? $default : $value;
    }
}
