@props(['problema', 'ultima'])

@if ($problema !== null)
    <p class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-red-900" role="alert">{{ $problema }}</p>
@else
    <p class="text-sm text-stone-600">Copias de seguridad al día. La última es del {{ $ultima?->format('d/m/Y H:i') }}.</p>
@endif
