@props(['grupos', 'personales', 'plegable' => true])

{{-- Contenido del menú: lo comparten la barra lateral y el cajón de pantallas chicas. --}}
<nav {{ $attributes->class('flex min-h-0 grow flex-col gap-1 overflow-y-auto px-3 py-4') }}>
    @foreach ($grupos as $grupo => $enlaces)
        @if (is_string($grupo) && $plegable)
            <div x-data="grupoMenu('{{ $grupo }}', {{ collect($enlaces)->contains('activo', true) ? 'true' : 'false' }})" class="flex flex-col">
                <button type="button" x-on:click="alternar()" x-bind:aria-expanded="abierto" class="flex min-h-11 items-center justify-between rounded-lg px-3 text-sm font-semibold text-aji-300 hover:bg-white/10 angosto:hidden">
                    {{ $grupo }}
                    <x-icono nombre="abajo" class="size-4 transition-transform" x-bind:class="abierto && 'rotate-180'" />
                </button>
                <ul x-bind:class="! abierto && 'hidden angosto:flex'" class="flex flex-col gap-0.5 pb-2 angosto:border-t angosto:border-white/15 angosto:pt-2">
                    @foreach ($enlaces as $enlace)
                        <li><x-menu-enlace :$enlace /></li>
                    @endforeach
                </ul>
            </div>
        @else
            <ul class="flex flex-col gap-0.5 pb-2">
                @foreach ($enlaces as $enlace)
                    <li><x-menu-enlace :$enlace /></li>
                @endforeach
            </ul>
        @endif
    @endforeach

    @if ($personales)
        <ul class="mt-auto flex flex-col gap-0.5 border-t border-white/15 pt-3">
            @foreach ($personales as $enlace)
                <li><x-menu-enlace :$enlace /></li>
            @endforeach
        </ul>
    @endif
</nav>
