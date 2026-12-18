<?php

declare(strict_types=1);

namespace App\Modulos\Autenticacion;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Login attempt limits for a deployment where every request reaches the API as 127.0.0.1 (Vite proxy), so the
 * client IP tells nobody apart. Follows the "device cookie" pattern (OWASP, Slow Down Online Guessing Attacks):
 *
 * - A browser where the uid already signed in carries an encrypted, HttpOnly device cookie for that uid. Its
 *   attempts count in a bucket of their own (uid + device), so nobody else can lock that user out of that browser.
 * - Attempts without that cookie count per uid and in one global "unknown device" bucket, which slows password
 *   guessing and spraying. Someone abusing them can only delay sign-ins from browsers not yet known for that uid.
 *
 * Attempts are counted before LDAP is contacted (no check-then-act race with several PHP workers). The global
 * bucket is refunded for successful logins and for infrastructure failures (SERVICE_UNAVAILABLE), the uid/device bucket
 * only for SERVICE_UNAVAILABLE. A successful login clears the bucket it used.
 */
final class LimiteIntentosLogin
{
    public const COOKIE = 'sialu_dispositivo';

    private const COOKIE_PATH = '/api/v1/login';

    private const MAX_DEVICE_ENTRIES = 10;

    private const GLOBAL_KEY = 'sialu-login:sin-dispositivo';

    public function __construct(private Request $request) {}

    /** @return array{key:string, trusted:bool} */
    public function bucket(string $uid): array
    {
        $nonce = $this->devices()[$uid] ?? null;

        return $nonce === null
            ? ['key' => 'sialu-login:uid:'.hash('sha256', $uid), 'trusted' => false]
            : ['key' => 'sialu-login:dispositivo:'.hash('sha256', $uid.'|'.$nonce), 'trusted' => true];
    }

    /** Seconds until the next attempt is allowed; 0 when it is allowed now. */
    public function blockedFor(array $bucket): int
    {
        $wait = 0;
        foreach ($this->limits($bucket) as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key), 1);
            }
        }

        return $wait;
    }

    public function hit(array $bucket): void
    {
        foreach (array_keys($this->limits($bucket)) as $key) {
            RateLimiter::hit($key, $this->decay());
        }
    }

    /** The attempt was not a guess (SERVICE_UNAVAILABLE): give it back. */
    public function refund(array $bucket): void
    {
        foreach (array_keys($this->limits($bucket)) as $key) {
            if (RateLimiter::attempts($key) > 0) {
                RateLimiter::decrement($key, $this->decay());
            }
        }
    }

    public function succeeded(array $bucket): void
    {
        RateLimiter::clear($bucket['key']);
        if (! $bucket['trusted'] && RateLimiter::attempts(self::GLOBAL_KEY) > 0) {
            RateLimiter::decrement(self::GLOBAL_KEY, $this->decay());
        }
    }

    /** Device cookie to attach to a successful login response (keeps an existing device id for the uid). */
    public function deviceCookie(string $uid): Cookie
    {
        $devices = $this->devices();
        $nonce = $devices[$uid] ?? bin2hex(random_bytes(32));
        unset($devices[$uid]);
        $devices[$uid] = $nonce;
        $devices = array_slice($devices, -self::MAX_DEVICE_ENTRIES, null, true);
        $days = max(1, (int) config('security.login.device_cookie_days', 180));

        return cookie(self::COOKIE, json_encode($devices, JSON_THROW_ON_ERROR), $days * 1440, self::COOKIE_PATH,
            null, config('session.secure'), true, false, 'strict');
    }

    /** @return array<string, int> bucket key => max attempts */
    private function limits(array $bucket): array
    {
        if ($bucket['trusted']) {
            return [$bucket['key'] => max(1, (int) config('security.login.max_attempts_per_device', 5))];
        }

        return [
            $bucket['key'] => max(1, (int) config('security.login.max_attempts', 5)),
            self::GLOBAL_KEY => max(1, (int) config('security.login.max_attempts_unknown_device', 30)),
        ];
    }

    private function decay(): int
    {
        return max(1, (int) config('security.login.decay_seconds', 300));
    }

    /** @return array<string, string> uid => device nonce, from the (already decrypted) device cookie */
    private function devices(): array
    {
        $raw = $this->request->cookie(self::COOKIE);
        if (! is_string($raw) || $raw === '' || strlen($raw) > 4096) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }
        $devices = [];
        foreach ($decoded as $uid => $nonce) {
            if (is_string($uid) && preg_match('/^[a-z0-9!_]{1,40}$/', $uid) === 1
                && is_string($nonce) && preg_match('/^[0-9a-f]{64}$/', $nonce) === 1) {
                $devices[$uid] = $nonce;
            }
        }

        return $devices;
    }
}
