<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra la sesión de cualquier cuenta que ya no tenga acceso (desactivada en users, o mecánico
 * desactivado). Así una desactivación surte efecto de inmediato, no solo en el siguiente login.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario !== null && ! $usuario->puedeIniciarSesion()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->with('status', 'Tu cuenta no tiene acceso activo. Contacta al administrador.');
        }

        return $next($request);
    }
}
