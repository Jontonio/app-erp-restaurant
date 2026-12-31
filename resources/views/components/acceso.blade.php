@props(['titulo', 'bajada' => null, 'ancho' => 'max-w-sm'])

{{-- Marco de las pantallas de ingreso: marca a la izquierda, formulario a la derecha. --}}
<main class="grid min-h-screen lg:grid-cols-[minmax(20rem,5fr)_7fr]">
    <div class="sobre-marca relative flex flex-col justify-between overflow-hidden bg-marca-900 text-white">
        <div class="flex items-center gap-3 p-5 lg:p-10">
            <span class="grid size-11 place-items-center rounded-lg bg-aji-400 text-marca-900"><x-icono nombre="cocina" class="size-7" /></span>
            <span class="font-titulo text-lg font-semibold">{{ config('app.name') }}</span>
        </div>

        {{-- Chakana: cruz andina escalonada. Solo decoración. --}}
        <svg class="absolute top-24 -right-20 hidden w-[24rem] text-marca-800 lg:block" viewBox="0 0 28 28" fill="currentColor" aria-hidden="true">
            <path d="M10 0h8v4h4v4h2v2h4v8h-4v2h-2v4h-4v4h-8v-4H6v-4H4v-2H0v-8h4V8h2V4h4z" />
            <path class="text-marca-900" d="M11.5 4h5v3.5h4v4H24v5h-3.5v4h-4V24h-5v-3.5h-4v-4H4v-5h3.5v-4h4z" />
            <path class="text-aji-400" d="M13 9h2v2h2v2h2v2h-2v2h-2v2h-2v-2h-2v-2H9v-2h2v-2h2z" />
        </svg>

        <p class="relative mt-auto hidden max-w-md p-10 font-titulo text-3xl leading-tight font-semibold lg:block">{{ App\Support\Menu::soloApp() ? 'Tu carta, tus ventas y tus comprobantes en un solo lugar.' : 'El pedido sale de la mesa y llega a cocina y caja al instante.' }}</p>
        <div class="greca relative" aria-hidden="true"></div>
    </div>

    <div class="flex items-start justify-center px-5 py-10 lg:items-center">
        <div class="flex w-full {{ $ancho }} flex-col gap-6">
            <div>
                <h1 class="titulo">{{ $titulo }}</h1>
                @if ($bajada)
                    <p class="mt-1 text-tinta-suave">{{ $bajada }}</p>
                @endif
            </div>

            {{ $slot }}
        </div>
    </div>
</main>
