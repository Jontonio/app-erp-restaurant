@props(['enlace'])

<a href="{{ route($enlace['ruta']) }}" title="{{ $enlace['texto'] }}" @if ($enlace['activo']) aria-current="page" @endif class="menu-enlace angosto:justify-center angosto:px-0">
    <x-icono :nombre="$enlace['icono']" />
    <span class="angosto:sr-only">{{ $enlace['texto'] }}</span>
</a>
