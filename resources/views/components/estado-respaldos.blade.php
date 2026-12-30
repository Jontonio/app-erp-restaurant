@props(['problema', 'ultima'])

@if ($problema !== null)
    <p class="aviso-peligro rounded-lg border px-4 py-3" role="alert">{{ $problema }}</p>
@else
    <p class="text-sm text-tinta-suave">Copias de seguridad al día. La última es del {{ $ultima?->format('d/m/Y H:i') }}.</p>
@endif
