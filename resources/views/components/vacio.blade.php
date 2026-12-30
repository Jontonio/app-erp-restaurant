@props(['icono' => 'pedido'])

<div {{ $attributes->class('vacio') }}>
    <x-icono :nombre="$icono" class="size-8 text-marca-600" />
    <div class="max-w-prose">{{ $slot }}</div>
</div>
