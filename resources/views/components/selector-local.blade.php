@props(['locales'])

@if ($locales->count() > 1)
    <label class="flex items-center gap-2 text-sm font-medium">
        Local
        <select wire:model.live="localId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
            @foreach ($locales as $local)
                <option value="{{ $local->id }}">{{ $local->nombre }}</option>
            @endforeach
        </select>
    </label>
@endif
