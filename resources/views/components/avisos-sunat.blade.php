@props(['avisos', 'local', 'enlace' => true])

@if ($avisos['por_vencer'] || $avisos['con_problema'] || $avisos['detenido'])
    <div class="aviso-peligro rounded-lg border px-4 py-3" role="alert">
        @if ($avisos['por_vencer'])
            <p>{{ $avisos['por_vencer'] === 1 ? 'Falta enviar 1 comprobante' : "Faltan enviar {$avisos['por_vencer']} comprobantes" }} a SUNAT. {{ $avisos['vence']->isPast() ? 'El plazo ya pasó' : 'El plazo termina' }} el {{ $avisos['vence']->format('d/m/Y') }}.</p>
        @endif
        @if ($avisos['con_problema'])
            <p>{{ $avisos['con_problema'] === 1 ? 'SUNAT no aceptó 1 comprobante.' : "SUNAT no aceptó {$avisos['con_problema']} comprobantes." }}</p>
        @endif
        @if ($avisos['detenido'])
            <p>El envío automático a SUNAT está detenido. Avisa a soporte.</p>
        @endif
        @can(App\Enums\Permiso::GestionarCajas->value)
            @if ($enlace)
                <a href="{{ route('sunat', ['local' => $local->id]) }}" class="underline">Ver los envíos</a>
            @endif
        @else
            <p>Avisa al administrador.</p>
        @endcan
    </div>
@endif
