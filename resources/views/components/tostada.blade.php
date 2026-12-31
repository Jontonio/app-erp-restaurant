@props(['tipo' => 'exito', 'fija' => false])

{{--
    Un aviso que sale en la esquina (resources/js/tostadas.js). Con "fija" es un problema que
    sigue ahí: se queda hasta que lo cierren. Livewire conserva los errores entre pedidos, así
    que un error ya avisado no se repite si la página solo se actualizó y nadie tocó nada.
--}}
@php
    $partes = collect(request()->input('components', []));
    $acciones = $partes->pluck('calls')->flatten(1)->pluck('method')->diff(['$refresh', 'revisar', 'revisarCarta']);
    $avisados = $partes->flatMap(fn ($parte) => data_get(json_decode($parte['snapshot'] ?? '', true), 'memo.errors', []))->flatten();
    $repetida = $acciones->isEmpty() && $avisados->contains(html_entity_decode(trim((string) $slot), ENT_QUOTES));
@endphp

@if ($fija || ! $repetida)
    <div hidden wire:key="tostada-{{ $fija ? md5((string) $slot) : uniqid() }}" x-data x-init="$store.tostadas.mostrar(@js($tipo), $el.innerHTML, { fija: @js($fija) })">{{ $slot }}</div>
@endif
