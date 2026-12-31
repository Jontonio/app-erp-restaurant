{{-- Comandas guardadas en la tableta que todavía no confirma el servidor. Los avisos salen como tostadas; aquí quedan las que alguien debe corregir o descartar. --}}
<div x-data="avisoCola" x-effect="avisar()" x-on:cola-cambio.window="actualizar()" x-cloak class="mx-auto flex max-w-7xl flex-col gap-2 px-4 sm:px-6 lg:px-8">
    <template x-for="registro in rechazados" x-bind:key="registro.clave">
        <div role="alert" class="mt-3 flex flex-wrap items-center gap-3 rounded-lg border border-peligro-borde bg-peligro-suave px-4 py-3">
            <p class="grow"><strong x-text="`No se envió: ${registro.etiqueta}.`"></strong> <span x-text="registro.mensaje"></span></p>
            <x-boton type="button" x-on:click="devolver(registro.clave)">Corregir</x-boton>
            <x-boton type="button" tipo="secundario" x-on:click="confirm('¿Descartar este pedido? No se enviará a cocina.') && quitar(registro.clave)">Descartar</x-boton>
        </div>
    </template>
</div>
