@props(['titulo', 'columnas', 'filas', 'vacio'])

{{-- Los números van a la derecha para compararlos de un vistazo. --}}
@php($numericas = collect($columnas)->map(fn ($columna) => in_array($columna, ['Cant.', 'Cantidad', 'Operaciones', 'Saldo', 'Vendido', 'Costo', 'Costo unitario', 'Margen', 'Monto', 'Importe', 'Subtotal', 'Descuento', 'Esperado', 'Contado', 'Diferencia', 'Valor'], true)))

<section class="min-w-0 overflow-x-auto tarjeta">
    <h2 class="border-b border-borde p-4 subtitulo">{{ $titulo }}</h2>
    <table class="w-full text-left text-sm">
        <thead class="border-b border-borde bg-lienzo text-tinta-suave">
            <tr>
                @foreach ($columnas as $columna)
                    <th scope="col" @class(['px-4 py-2 font-medium', 'text-right' => $numericas[$loop->index]])>{{ $columna }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-borde">
            @forelse ($filas as $fila)
                <tr>
                    @foreach ($fila as $celda)
                        <td @class(['px-4 py-2', 'text-right whitespace-nowrap' => $numericas[$loop->index]])>{{ $celda }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($columnas) }}" class="px-4 py-3 text-tinta-suave">{{ $vacio }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</section>
