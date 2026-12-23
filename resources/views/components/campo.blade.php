@props(['nombre', 'etiqueta', 'ayuda' => null])

<div class="flex flex-col gap-1">
    <label for="{{ $nombre }}" class="text-sm font-medium">{{ $etiqueta }}</label>

    @if ($slot->isEmpty())
        <input id="{{ $nombre }}" wire:model="{{ $nombre }}"
            {{ $attributes->merge(['type' => 'text'])->class('min-h-11 rounded-lg border border-stone-300 bg-white px-3') }}>
    @else
        {{ $slot }}
    @endif

    @if ($ayuda)
        <p class="text-sm text-stone-500">{{ $ayuda }}</p>
    @endif

    @error($nombre)
        <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
    @enderror
</div>
