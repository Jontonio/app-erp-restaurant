@php
    $enPlataforma = request()->is('plataforma', 'plataforma/*');
    $usuario = auth($enPlataforma ? 'plataforma' : 'web')->user();
@endphp

@if ($usuario)
    @php
        $menu = app(App\Support\Menu::class);
        $grupos = $enPlataforma ? [$menu->plataforma()] : $menu->grupos($usuario);
        $personales = $enPlataforma ? [] : $menu->personales($usuario);
        $total = collect($grupos)->flatten(1)->count();
        // El dueño y el administrador tienen portada; el personal va directo a su pantalla.
        if (! $enPlataforma && ! $usuario->rol()?->entraConPin()) {
            $grupos = [[$menu->enlace('inicio', 'Inicio', 'inicio')], ...$grupos];
        }
        $marca = $enPlataforma ? 'Plataforma' : ($usuario->empresa->nombre_comercial ?: $usuario->empresa->razon_social);
        $portada = route($enPlataforma ? 'plataforma.empresas' : 'inicio');
        $salir = route($enPlataforma ? 'plataforma.salir' : 'salir');
        $detalle = $enPlataforma ? 'Superadministrador' : ($usuario->rol()?->etiqueta() ?? 'Sin rol');
        $plegable = $total > 6;
        // Abajo caben cinco: los de uso diario y "Más", que abre el menú completo.
        $directos = collect($grupos)->flatten(1)->take(4);
    @endphp

    {{-- Pantallas anchas: menú lateral fijo. --}}
    <aside class="sobre-marca fixed inset-y-0 left-0 z-30 hidden w-64 flex-col bg-marca-900 text-white lg:flex angosto:w-18 print:hidden">
        <a href="{{ $portada }}" title="{{ $marca }}" class="flex min-h-18 items-center gap-3 px-4 py-3 angosto:justify-center angosto:px-2">
            <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-aji-400 font-titulo text-xl font-bold text-marca-900" aria-hidden="true">{{ mb_strtoupper(mb_substr($marca, 0, 1)) }}</span>
            <span class="line-clamp-2 font-titulo leading-tight font-semibold angosto:sr-only">{{ $marca }}</span>
        </a>
        <div class="greca shrink-0" aria-hidden="true"></div>

        <x-menu-lateral :$grupos :$personales :$plegable aria-label="Menú principal" />

        <div class="flex items-center gap-2 border-t border-white/15 p-3 angosto:flex-col">
            <p class="min-w-0 grow px-2 text-sm leading-tight angosto:sr-only">
                <span class="block truncate font-semibold">{{ $usuario->name }}</span>
                <span class="block truncate text-marca-200">{{ $detalle }}</span>
            </p>
            <button type="button" x-data="contraerMenu" x-on:click="alternar()" x-bind:aria-label="contraido ? 'Ampliar el menú' : 'Contraer el menú'" x-bind:title="contraido ? 'Ampliar el menú' : 'Contraer el menú'" class="grid size-11 place-items-center rounded-lg hover:bg-white/10">
                <x-icono nombre="panel" class="angosto:rotate-180" />
            </button>
            <form method="POST" action="{{ $salir }}">
                @csrf
                <button type="submit" title="Salir" class="grid size-11 place-items-center rounded-lg hover:bg-white/10">
                    <x-icono nombre="salir" /><span class="sr-only">Salir</span>
                </button>
            </form>
        </div>
    </aside>

    {{-- Celular y tableta vertical: cabecera, barra inferior y cajón. El role solo existe con el
         cajón abierto: sin-red.js no recarga la página mientras haya un diálogo. --}}
    <div x-data="{ abierto: false }" x-on:keydown.escape.window="abierto = false" class="contents lg:hidden print:hidden">
        <header class="sobre-marca sticky top-0 z-20 bg-marca-900 text-white lg:hidden print:hidden">
            <div class="flex min-h-14 items-center gap-3 px-4">
                <a href="{{ $portada }}" class="flex min-h-11 min-w-0 grow items-center font-titulo font-semibold"><span class="truncate">{{ $marca }}</span></a>
                <span class="max-w-32 truncate text-sm text-marca-100">{{ $usuario->name }}</span>
            </div>
            <div class="greca h-1.5" style="mask-size: 24px 6px" aria-hidden="true"></div>
        </header>

        <nav aria-label="Accesos directos" class="fixed inset-x-0 bottom-0 z-30 flex border-t border-borde bg-superficie pb-[env(safe-area-inset-bottom)] lg:hidden print:hidden">
            @foreach ($directos as $enlace)
                <a href="{{ route($enlace['ruta']) }}" @if ($enlace['activo']) aria-current="page" @endif class="menu-inferior">
                    <x-icono :nombre="$enlace['icono']" class="size-6" />
                    <span class="max-w-full truncate">{{ $enlace['texto'] }}</span>
                </a>
            @endforeach
            <button type="button" x-on:click="abierto = true" x-bind:aria-expanded="abierto" aria-haspopup="dialog" class="menu-inferior">
                <x-icono nombre="menu" class="size-6" />
                <span>Más</span>
            </button>
        </nav>

        <div x-show="abierto" x-cloak x-transition.opacity.duration.150ms x-on:click.self="abierto = false" class="fixed inset-0 z-40 bg-marca-950/60 lg:hidden">
            <div x-trap.noscroll="abierto" x-bind:role="abierto && 'dialog'" aria-modal="true" aria-label="Menú" class="sobre-marca ml-auto flex h-full w-80 max-w-[88vw] flex-col bg-marca-900 text-white">
                <div class="flex items-center justify-between gap-3 py-2 pr-2 pl-5">
                    <p class="min-w-0 leading-tight"><span class="block truncate font-semibold">{{ $usuario->name }}</span><span class="block text-sm text-marca-200">{{ $detalle }}</span></p>
                    <button type="button" x-on:click="abierto = false" class="grid size-12 place-items-center rounded-lg hover:bg-white/10"><x-icono nombre="cerrar" class="size-6" /><span class="sr-only">Cerrar el menú</span></button>
                </div>
                <div class="greca shrink-0" aria-hidden="true"></div>
                <x-menu-lateral :$grupos :$personales :$plegable aria-label="Menú completo" />
                <form method="POST" action="{{ $salir }}" class="border-t border-white/15 p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                    @csrf
                    <button type="submit" class="menu-enlace w-full"><x-icono nombre="salir" /> Salir</button>
                </form>
            </div>
        </div>
    </div>
@endif
