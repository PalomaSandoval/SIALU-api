<?php

namespace App\Modulos\Autenticacion;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AutenticacionController extends Controller
{
    public function csrf(Request $request)
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function login(InicioSesionRequest $request, AutenticacionService $auth, GestorSesion $session, LimiteIntentosLogin $limits)
    {
        if ($auth->authenticated() && $auth->validateSession()) {
            return response()->json(['data' => $auth->user()]);
        }
        $uid = $request->validated('uid');
        $enabled = (bool) config('security.login.throttle_enabled', true);
        $bucket = $limits->bucket($uid);
        if ($enabled) {
            $wait = $limits->blockedFor($bucket);
            if ($wait > 0) {
                return response()->json(['message' => 'Demasiados intentos. Intente nuevamente más tarde.'], 429)
                    ->header('Retry-After', (string) $wait);
            }
            $limits->hit($bucket);
        }
        try {
            $user = $auth->login($uid, $request->validated('password'));
        } catch (AutenticacionException $exception) {
            if ($enabled && $exception->reason() === AutenticacionException::SERVICE_UNAVAILABLE) {
                $limits->refund($bucket);
            }
            throw $exception;
        }
        if ($enabled) {
            $limits->succeeded($bucket);
        }

        return response()->json(['data' => $user->toSessionArray(), 'session' => [
            'id' => $session->sessionRecordId(),
        ]])->withCookie($limits->deviceCookie($uid));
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
