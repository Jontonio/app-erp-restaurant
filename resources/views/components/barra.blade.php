@php
    $enPlataforma = request()->is('plataforma', 'plataforma/*');
    $usuario = auth($enPlataforma ? 'plataforma' : 'web')->user();
@endphp

@if ($usuario)
    <header class="border-b border-stone-200 bg-white print:hidden">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3">
            @if ($enPlataforma)
                <a href="{{ route('plataforma.empresas') }}" class="font-semibold text-amber-800">Plataforma</a>

                <nav class="flex flex-wrap gap-x-4 text-sm">
                    <a href="{{ route('plataforma.empresas') }}" class="py-2 hover:underline">Empresas</a>
                    <a href="{{ route('plataforma.vigilancia') }}" class="py-2 hover:underline">Vigilancia</a>
                </nav>
            @else
                <a href="{{ route('inicio') }}" class="font-semibold text-amber-800">{{ $usuario->empresa->razon_social }}</a>

                <nav class="flex flex-wrap gap-x-4 text-sm">
                    @can(App\Enums\Permiso::VerMesas->value)
                        <a href="{{ route('mesas') }}" class="py-2 hover:underline">Mesas</a>
                        <a href="{{ route('pedidos') }}" class="py-2 hover:underline">Pedidos</a>
                    @endcan
                    @can(App\Enums\Permiso::VerCocina->value)
                        <a href="{{ route('cocina') }}" class="py-2 hover:underline">Cocina</a>
                    @endcan
                    @can(App\Enums\Permiso::MarcarAgotados->value)
                        <a href="{{ route('agotados') }}" class="py-2 hover:underline">Agotados</a>
                    @endcan
                    @can(App\Enums\Permiso::OperarCaja->value)
                        <a href="{{ route('caja') }}" class="py-2 hover:underline">Caja</a>
                        <a href="{{ route('impresion') }}" class="py-2 hover:underline">Impresión</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarCajas->value)
                        <a href="{{ route('cierre') }}" class="py-2 hover:underline">Cierre del día</a>
                        <a href="{{ route('piloto') }}" class="py-2 hover:underline">Piloto</a>
                        <a href="{{ route('sunat') }}" class="py-2 hover:underline">SUNAT</a>
                        <a href="{{ route('control') }}" class="py-2 hover:underline">Comprobantes</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarStock->value)
                        <a href="{{ route('stock') }}" class="py-2 hover:underline">Stock</a>
                        <a href="{{ route('insumos') }}" class="py-2 hover:underline">Insumos</a>
                        <a href="{{ route('compras') }}" class="py-2 hover:underline">Compras</a>
                        <a href="{{ route('proveedores') }}" class="py-2 hover:underline">Proveedores</a>
                        <a href="{{ route('kardex') }}" class="py-2 hover:underline">Kardex</a>
                    @endcan
                    @can(App\Enums\Permiso::VerReportes->value)
                        <a href="{{ route('reportes') }}" class="py-2 hover:underline">Reportes</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarCarta->value)
                        <a href="{{ route('recetas') }}" class="py-2 hover:underline">Recetas</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarSalones->value)
                        <a href="{{ route('admin.salones') }}" class="py-2 hover:underline">Salones</a>
                    @endcan
                    @can(App\Enums\Permiso::VerCarta->value)
                        <a href="{{ route('carta') }}" class="py-2 hover:underline">Carta</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarCarta->value)
                        <a href="{{ route('admin.carta') }}" class="py-2 hover:underline">Editar carta</a>
                        <a href="{{ route('admin.promociones') }}" class="py-2 hover:underline">Promociones</a>
                        <a href="{{ route('admin.estaciones') }}" class="py-2 hover:underline">Estaciones</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarUsuarios->value)
                        <a href="{{ route('admin.usuarios') }}" class="py-2 hover:underline">Usuarios</a>
                    @endcan
                    @can(App\Enums\Permiso::GestionarDispositivos->value)
                        <a href="{{ route('admin.dispositivos') }}" class="py-2 hover:underline">Equipos</a>
                        <a href="{{ route('admin.impresoras') }}" class="py-2 hover:underline">Impresoras</a>
                    @endcan
                    @can(App\Enums\Permiso::ConfigurarFacturacion->value)
                        <a href="{{ route('admin.facturacion') }}" class="py-2 hover:underline">Facturación</a>
                    @endcan
                    @if ($usuario->rol())
                        <a href="{{ route('guia') }}" class="py-2 hover:underline">Guía</a>
                    @endif
                    @unless ($usuario->rol()?->entraConPin())
                        <a href="{{ route('cuenta') }}" class="py-2 hover:underline">Mi cuenta</a>
                    @endunless
                </nav>
            @endif

            <form method="POST" action="{{ route($enPlataforma ? 'plataforma.salir' : 'salir') }}" class="ml-auto flex items-center gap-3">
                @csrf
                <span class="text-sm text-stone-600">{{ $usuario->name }}</span>
                <x-boton tipo="secundario">Salir</x-boton>
            </form>
        </div>
    </header>
@endif
