<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        {{-- La cola de envíos de la tableta solo manda los pedidos de quien inició sesión. --}}
        <meta name="usuario" content="{{ auth('web')->id() }}">

        @if (app(App\Support\EmpresaActual::class)->id() !== null && auth('web')->user()?->can(App\Enums\Permiso::AtenderMesas->value))
            {{-- Pantallas que la tableta guarda para poder abrirlas sin conexión. --}}
            @php($localDeTrabajo = app(App\Services\Acceso\LocalesDeTrabajo::class)->de(auth('web')->user())->first())
            @if ($localDeTrabajo)
                <meta name="precargar" content="{{ json_encode([
                    route('mesas', absolute: false),
                    route('pedidos', absolute: false),
                    route('guia', absolute: false),
                    route('pedido.nuevo', ['canal' => 'llevar', 'local' => $localDeTrabajo->id], false),
                    route('pedido.nuevo', ['canal' => 'delivery', 'local' => $localDeTrabajo->id], false),
                ]) }}">
            @endif
        @endif

        {{-- PWA: la tableta instala el sistema como app (RNF-10) --}}
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="theme-color" content="#b45309">
        <link rel="icon" href="/icons/icon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icons/icono-192.png">

        <title>{{ $title ?? config('app.name') }}</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @livewireStyles
    </head>
    <body class="min-h-screen bg-stone-50 text-stone-900 antialiased">
        <x-barra />

        <x-aviso-cola />

        {{-- Solo en páginas de una empresa: el panel de plataforma no tiene empresa activa. --}}
        @if (app(App\Support\EmpresaActual::class)->id() !== null && auth('web')->user()?->can('tomar-pedido', App\Enums\CanalVenta::Llevar))
            <livewire:platos-listos />
        @endif

        {{ $slot }}

        @livewireScripts
    </body>
</html>
