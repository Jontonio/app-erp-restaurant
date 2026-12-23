<?php

use App\Models\User;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Broadcast;

/*
| Todas las empresas comparten el mismo servidor Reverb: cada canal lleva el id
| de la empresa y del local. Los nombres se arman con EmpresaActual::canal().
*/

$accedeAlLocal = fn (User $user, string $empresa, string $local): bool => $empresa === (string) app(EmpresaActual::class)->id()
    && $user->trabajaEn((int) $local);

Broadcast::channel('empresa.{empresa}.user.{id}', function (User $user, string $empresa, string $id): bool {
    return $empresa === (string) app(EmpresaActual::class)->id() && $id === (string) $user->id;
});

// Comandas por estación: cocina, horno, parrilla, bar.
Broadcast::channel(
    'empresa.{empresa}.local.{local}.estacion.{estacion}',
    fn (User $user, string $empresa, string $local, string $estacion): bool => $accedeAlLocal($user, $empresa, $local),
);

// Cuentas abiertas para caja.
Broadcast::channel('empresa.{empresa}.local.{local}.caja', $accedeAlLocal);

// Plano de mesas.
Broadcast::channel('empresa.{empresa}.local.{local}.mesas', $accedeAlLocal);

// Cambios de carta y agotados.
Broadcast::channel('empresa.{empresa}.local.{local}.carta', $accedeAlLocal);
