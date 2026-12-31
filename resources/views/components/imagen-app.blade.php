@props(['campo', 'rotulo', 'vista', 'guardada'])

@php([$etiqueta, $ayuda, $lado] = $rotulo)

{{-- Se reduce en el navegador antes de subirla, igual que la foto de un plato. --}}
<div x-data="{ subiendo: false, error: '' }" class="flex min-w-0 flex-col gap-2">
    <label for="{{ $campo }}" class="text-sm font-medium">{{ $etiqueta }}</label>
    @if ($vista)
        <img src="{{ $vista }}" alt="{{ $etiqueta }}" class="h-28 w-fit max-w-full rounded-lg border border-borde bg-white object-contain">
    @endif
    <input id="{{ $campo }}" type="file" accept="image/jpeg,image/png,image/webp" x-bind:disabled="subiendo" class="max-w-full text-sm file:mr-3 file:min-h-11 file:cursor-pointer file:rounded-lg file:border file:border-solid file:border-borde-fuerte file:bg-superficie file:px-4 file:font-medium"
        x-on:change="
            const archivo = $event.target.files[0];
            if (! archivo) return;
            subiendo = true; error = '';
            try {
                const imagen = await reducirFoto(archivo, {{ $lado }});
                await new Promise((listo, fallo) => $wire.upload('imagenes.{{ $campo }}', imagen, listo, fallo));
            } catch { error = 'No se pudo leer la imagen. Prueba con otra.'; }
            subiendo = false;
        ">
    <p class="text-sm text-tinta-tenue">{{ $ayuda }}</p>
    @if ($guardada)
        <label class="flex min-h-11 items-center gap-2"><input type="checkbox" wire:model.live="quitar.{{ $campo }}" class="size-5"> Quitar</label>
    @endif
    <p x-show="subiendo" x-cloak class="text-sm text-tinta-suave">Subiendo…</p>
    <p x-show="error" x-cloak x-text="error" class="text-sm text-peligro" role="alert"></p>
    @error("imagenes.{$campo}")
        <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
    @enderror
</div>
