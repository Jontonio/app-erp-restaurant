@props(['tipo' => 'principal'])

<button {{ $attributes->merge(['type' => 'submit'])->class([
    'boton',
    'boton-principal' => $tipo === 'principal',
    'boton-secundario' => $tipo === 'secundario',
    'boton-peligro' => $tipo === 'peligro',
]) }}>{{ $slot }}</button>
