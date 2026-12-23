<?php

namespace App\Http\Controllers;

use App\Services\Acceso\VinculoDispositivo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SalirController extends Controller
{
    /**
     * En un equipo vinculado vuelve al ingreso con PIN para el siguiente usuario.
     */
    public function empresa(Request $request, VinculoDispositivo $vinculo): RedirectResponse
    {
        $this->cerrarSesion($request, 'web');

        return to_route($vinculo->actual() === null ? 'login' : 'acceso.pin');
    }

    public function plataforma(Request $request): RedirectResponse
    {
        $this->cerrarSesion($request, 'plataforma');

        return to_route('plataforma.login');
    }

    private function cerrarSesion(Request $request, string $guard): void
    {
        Auth::guard($guard)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
