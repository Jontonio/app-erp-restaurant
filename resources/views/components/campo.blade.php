@props(['nombre', 'etiqueta', 'ayuda' => null])

@php
    $conError = $errors->has($nombre);
    $descripcion = collect([$ayuda ? "{$nombre}-ayuda" : null, $conError ? "{$nombre}-error" : null])->filter()->join(' ');
    // El control que llega por el slot también queda unido a su ayuda y a su error.
    $accesible = trim(($conError ? 'aria-invalid="true" ' : '').($descripcion ? "aria-describedby=\"{$descripcion}\"" : ''));
@endphp

<div class="flex min-w-0 flex-col gap-1">
    <label for="{{ $nombre }}" class="text-sm font-medium">{{ $etiqueta }}</label>

    @if ($slot->isEmpty())
        <input id="{{ $nombre }}" wire:model="{{ $nombre }}" {!! $accesible !!}
            {{ $attributes->merge(['type' => 'text'])->class('control w-full') }}>
    @else
        {!! str_replace("id=\"{$nombre}\"", trim("id=\"{$nombre}\" {$accesible}"), (string) $slot) !!}
    @endif

    @if ($ayuda)
        <p id="{{ $nombre }}-ayuda" class="text-sm text-tinta-tenue">{{ $ayuda }}</p>
    @endif

    @error($nombre)
        <p id="{{ $nombre }}-error" class="text-sm text-peligro" role="alert">{{ $message }}</p>
    @enderror
</div>
