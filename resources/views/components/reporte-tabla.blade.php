@props(['titulo', 'columnas', 'filas', 'vacio'])

<section class="min-w-0 overflow-x-auto rounded-xl border border-stone-200 bg-white">
    <h2 class="border-b border-stone-200 p-4 text-lg font-semibold">{{ $titulo }}</h2>
    <table class="w-full text-left text-sm">
        <thead class="border-b border-stone-200 text-stone-600">
            <tr>
                @foreach ($columnas as $columna)
                    <th class="px-3 py-2 font-medium">{{ $columna }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-stone-200">
            @forelse ($filas as $fila)
                <tr>
                    @foreach ($fila as $celda)
                        <td class="px-3 py-2">{{ $celda }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($columnas) }}" class="px-3 py-3 text-stone-600">{{ $vacio }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</section>
