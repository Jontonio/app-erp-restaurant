{{-- Todos los avisos del sistema salen aquí, encima de cualquier pantalla. --}}
<div x-data class="pointer-events-none fixed inset-x-3 top-20 z-60 flex flex-col items-end gap-2 sm:left-auto sm:w-96 lg:top-4 lg:right-4 print:hidden">
    <template x-for="tostada in $store.tostadas.lista" x-bind:key="tostada.id">
        <div class="tostada" x-bind:class="`tostada-${tostada.tipo}`" x-bind:role="tostada.tipo === 'peligro' ? 'alert' : 'status'"
            x-on:mouseenter="$store.tostadas.pausar(tostada.id)" x-on:mouseleave="$store.tostadas.contar(tostada.id)">
            <span class="tostada-icono">
                <x-icono nombre="exito" x-show="tostada.tipo === 'exito'" />
                <x-icono nombre="alerta" x-show="tostada.tipo !== 'exito'" />
            </span>
            <div class="min-w-0 grow self-center py-1 [&_a]:font-medium [&_a]:text-marca-700 [&_a]:underline" x-html="tostada.html"></div>
            <button type="button" x-on:click="$store.tostadas.quitar(tostada.id)" class="-my-1 -mr-2 grid size-11 shrink-0 place-items-center rounded-lg text-tinta-suave hover:bg-lienzo">
                <x-icono nombre="cerrar" /><span class="sr-only">Cerrar aviso</span>
            </button>
        </div>
    </template>
</div>
