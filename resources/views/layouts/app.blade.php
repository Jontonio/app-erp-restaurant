<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        {{-- La cola de envíos de la tableta solo manda los pedidos de quien inició sesión. --}}
        <meta name="usuario" content="{{ auth('web')->id() }}">

        @if (! App\Support\Menu::soloApp() && app(App\Support\EmpresaActual::class)->id() !== null && auth('web')->user()?->can(App\Enums\Permiso::AtenderMesas->value))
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
        <meta name="theme-color" content="#381028">
        <link rel="icon" href="/icons/icon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icons/icono-192.png">

        <title>{{ $title ?? config('app.name') }}</title>

        {{-- Antes de pintar, para que el menú no salte de ancho. --}}
        <script>try { document.documentElement.dataset.menu = JSON.parse(localStorage.getItem('erp-menu')) || 'ancho' } catch { }</script>

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @livewireStyles
    </head>
    <body class="min-h-screen bg-lienzo text-tinta antialiased">
        @php($conMenu = auth(request()->is('plataforma', 'plataforma/*') ? 'plataforma' : 'web')->check())

        @if ($conMenu)
            <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-superficie focus:px-4 focus:py-3 focus:font-medium">Saltar al contenido</a>
        @endif

        <x-barra />

        <div id="contenido" tabindex="-1" @class(['outline-none', 'pb-24 lg:pb-0 lg:pl-64 angosto:pl-18 print:p-0' => $conMenu])>
        <x-tostadas />
        <x-aviso-cola />

        {{-- Solo en páginas de una empresa: el panel de plataforma no tiene empresa activa. --}}
        @if (! App\Support\Menu::soloApp() && app(App\Support\EmpresaActual::class)->id() !== null && auth('web')->user()?->can('tomar-pedido', App\Enums\CanalVenta::Llevar))
            <livewire:platos-listos />
        @endif

        {{ $slot }}
        </div>

        @livewireScripts
    </body>
</html>
