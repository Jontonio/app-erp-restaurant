{{-- Comandas guardadas en la tableta que todavía no confirma el servidor. --}}
<div x-data="avisoCola" x-on:cola-cambio.window="actualizar()" x-cloak class="mx-auto flex max-w-6xl flex-col gap-2 px-4">
    <p x-show="sinRed" role="status" class="mt-3 rounded-lg border border-amber-400 bg-amber-100 px-4 py-3">
        <strong>Sin conexión.</strong> Ves la última copia guardada. Puedes tomar pedidos en cuentas que ya abriste, para llevar y delivery. Se actualizará sola.
    </p>

    <p x-show="pendientes.length && cola.detenida" role="status" class="mt-3 rounded-lg border border-amber-400 bg-amber-100 px-4 py-3">
        <strong x-text="pendientes.length === 1 ? '1 pedido sin enviar.' : `${pendientes.length} pedidos sin enviar.`"></strong>
        <span x-text="{
            red: 'No hay conexión. Están guardados en esta tableta y se enviarán solos.',
            servidor: 'El servidor no responde. Están guardados y se reintenta solo.',
            sesion: 'Vuelve a entrar para enviarlos.',
        }[cola.detenida]"></span>
        <a x-show="cola.detenida === 'sesion'" href="{{ route('inicio') }}" class="underline">Entrar</a>
    </p>

    <template x-for="registro in rechazados" x-bind:key="registro.clave">
        <div role="alert" class="mt-3 flex flex-wrap items-center gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-3">
            <p class="grow"><strong x-text="`No se envió: ${registro.etiqueta}.`"></strong> <span x-text="registro.mensaje"></span></p>
            <x-boton type="button" x-on:click="devolver(registro.clave)">Corregir</x-boton>
            <x-boton type="button" tipo="secundario" x-on:click="confirm('¿Descartar este pedido? No se enviará a cocina.') && quitar(registro.clave)">Descartar</x-boton>
        </div>
    </template>

    <p x-show="deOtros" role="status" class="mt-3 rounded-lg border border-amber-400 bg-amber-100 px-4 py-3">
        Esta tableta guarda pedidos sin enviar de <strong x-text="deOtros"></strong>. Se enviarán cuando vuelva a entrar aquí.
    </p>
</div>
