@props(['problema', 'ultima'])

@if ($problema !== null)
    <x-tostada tipo="peligro" fija>{{ $problema }}</x-tostada>
    <p class="text-sm text-peligro">Las copias de seguridad necesitan atención.</p>
@else
    <p class="text-sm text-tinta-suave">Copias de seguridad al día. La última es del {{ $ultima?->format('d/m/Y H:i') }}.</p>
@endif
