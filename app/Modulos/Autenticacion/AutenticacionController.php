<?php

namespace App\Modulos\Autenticacion;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AutenticacionController extends Controller
{
    public function csrf(Request $request)
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function login(InicioSesionRequest $request, AutenticacionService $auth, GestorSesion $session)
    {
        if ($auth->authenticated() && $auth->validateSession()) {
            return response()->json(['data' => $auth->user()]);
        }
        $key = 'sialu-login:'.hash('sha256', $request->ip().'|'.$request->validated('uid'));
        $ipKey = 'sialu-login-ip:'.hash('sha256', $request->ip());
        $enabled = (bool) config('security.login.throttle_enabled', true);
        if ($enabled && (RateLimiter::tooManyAttempts($key, (int) config('security.login.max_attempts', 5))
            || RateLimiter::tooManyAttempts($ipKey, (int) config('security.login.max_attempts_per_ip', 30)))) {
            return response()->json(['message' => 'Demasiados intentos. Intente nuevamente más tarde.'], 429)
                ->header('Retry-After', (string) max(RateLimiter::availableIn($key), RateLimiter::availableIn($ipKey)));
        }
        try {
            $user = $auth->login($request->validated('uid'), $request->validated('password'));
        } catch (AutenticacionException $exception) {
            if ($enabled && $exception->reason() !== AutenticacionException::SERVICE_UNAVAILABLE) {
                RateLimiter::hit($key, (int) config('security.login.decay_seconds', 300));
                RateLimiter::hit($ipKey, (int) config('security.login.decay_seconds', 300));
            }
            throw $exception;
        }
        RateLimiter::clear($key);

        return response()->json(['data' => $user->toSessionArray(), 'session' => [
            'id' => $session->sessionRecordId(),
        ]]);
    }

    public function logout(AutenticacionService $auth)
    {
        $auth->logout();

        return response()->noContent();
    }

    public function me(GestorSesion $session, AutorizacionService $authorization)
    {
        return response()->json(['data' => $session->user(), 'permissions' => $authorization->permissions()]);
    }
}
