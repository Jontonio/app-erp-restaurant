<?php

use App\Enums\CanalVenta;
use App\Enums\TipoProducto;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Categoria;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Models\ProductoLocal;
use App\Models\Variante;
use App\Services\Carta\GuardarProducto;
use App\Support\EmpresaActual;
use App\Support\Menu;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Producto')] class extends Component
{
    use EligeLocal, WithFileUploads;

    #[Locked]
    public ?int $productoId = null;

    public string $tipo = 'simple';

    public ?int $categoriaId = null;

    public string $nombre = '';

    public string $nombreCorto = '';

    public string $descripcion = '';

    public string $sinonimos = '';

    public bool $activo = true;

    public $foto = null;

    public bool $quitarFoto = false;

    public ?int $estacionId = null;

    public bool $disponible = true;

    /** @var list<array{id: ?int, nombre: string, activo: bool, precios: array<string, ?string>}> */
    public array $variantes = [];

    /** @var list<array{id: ?int, nombre: string, minimo: int|string, maximo: int|string, opciones: list<array{id: ?int, nombre: string, costo_extra: string}>}> */
    public array $grupos = [];

    /** @var list<array{variante_id: int|string|null, cantidad: int|string}> */
    public array $componentes = [];

    public function mount(?Producto $producto = null): void
    {
        if ($producto?->exists) {
            $this->cargar($producto);

            return;
        }

        Gate::authorize('editar-carta-comun');
        $this->categoriaId = Categoria::where('activo', true)->orderBy('orden')->orderBy('id')->value('id');
        $this->agregarVariante('Único');
    }

    public function updatedLocalId(): void
    {
        $this->cargarLocal();
    }

    public function agregarVariante(string $nombre = ''): void
    {
        $this->variantes[] = ['id' => null, 'nombre' => $nombre, 'activo' => true, 'precios' => $this->sinPrecios()];
    }

    public function quitarVariante(int $indice): void
    {
        // Una variante guardada no se borra, se desactiva: puede estar en pedidos.
        if (($this->variantes[$indice]['id'] ?? null) === null) {
            unset($this->variantes[$indice]);
            $this->variantes = array_values($this->variantes);
        }
    }

    public function agregarGrupo(): void
    {
        $this->grupos[] = ['id' => null, 'nombre' => '', 'minimo' => 1, 'maximo' => 1, 'opciones' => [$this->opcionVacia()]];
    }

    public function quitarGrupo(int $indice): void
    {
        unset($this->grupos[$indice]);
        $this->grupos = array_values($this->grupos);
    }

    public function agregarOpcion(int $grupo): void
    {
        if (isset($this->grupos[$grupo])) {
            $this->grupos[$grupo]['opciones'][] = $this->opcionVacia();
        }
    }

    public function quitarOpcion(int $grupo, int $indice): void
    {
        unset($this->grupos[$grupo]['opciones'][$indice]);
        $this->grupos[$grupo]['opciones'] = array_values($this->grupos[$grupo]['opciones']);
    }

    public function agregarComponente(): void
    {
        $this->componentes[] = ['variante_id' => null, 'cantidad' => 1];
    }

    public function quitarComponente(int $indice): void
    {
        unset($this->componentes[$indice]);
        $this->componentes = array_values($this->componentes);
    }

    public function guardar(GuardarProducto $guardarProducto, EmpresaActual $empresa): void
    {
        $producto = $this->productoId === null ? new Producto : Producto::findOrFail($this->productoId);
        $puedeComun = Gate::allows('editar-carta-comun');
        abort_if(! $producto->exists && ! $puedeComun, 403);

        $local = $this->localElegido();
        $esCombo = ($producto->exists ? $producto->tipo->value : $this->tipo) === TipoProducto::Combo->value;

        $this->normalizar();
        $this->withValidator(fn (Validator $validator) => $validator->after(
            fn (Validator $validator) => $this->comprobarConjunto($validator, $local, $esCombo),
        ))->validate([
            ...$this->reglasLocal($local, $esCombo),
            ...($puedeComun ? $this->reglasComunes($producto, $esCombo, $empresa) : []),
        ]);

        $fotoAnterior = $producto->foto;
        $rutaFoto = $this->guardarFoto($producto, $empresa, $puedeComun);

        $guardarProducto->handle(
            $producto,
            $puedeComun ? $this->datosComunes($rutaFoto) : null,
            array_map(fn (array $variante): array => [
                'id' => $variante['id'],
                'nombre' => $variante['nombre'],
                'activo' => (bool) $variante['activo'],
                'precios' => $variante['precios'],
            ], $this->variantes),
            $local,
            ['estacion_id' => $this->estacionId, 'disponible' => $this->disponible],
        );

        if ($fotoAnterior !== null && $producto->foto !== $fotoAnterior) {
            Storage::disk('local')->delete($fotoAnterior);
        }

        session()->flash('aviso', "Se guardó {$producto->nombre}.");
        $this->redirectRoute('admin.carta', ['local' => $local->id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $producto = $this->productoId === null ? null : Producto::findOrFail($this->productoId);

        return [
            'producto' => $producto,
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'puedeComun' => Gate::allows('editar-carta-comun'),
            'categorias' => Categoria::orderBy('orden')->orderBy('id')->get(),
            'estaciones' => Estacion::where('local_id', $local->id)->where('activo', true)->orderBy('nombre')->get(),
            'variantesParaCombo' => $this->tipo === TipoProducto::Combo->value ? $this->variantesParaCombo() : [],
        ];
    }

    private function cargar(Producto $producto): void
    {
        $producto->load(['sinonimos', 'grupos.opciones', 'componentes']);

        $this->productoId = $producto->id;
        $this->tipo = $producto->tipo->value;
        $this->categoriaId = $producto->categoria_id;
        $this->nombre = $producto->nombre;
        $this->nombreCorto = (string) $producto->nombre_corto;
        $this->descripcion = (string) $producto->descripcion;
        $this->sinonimos = $producto->sinonimos->pluck('texto')->join(', ');
        $this->activo = $producto->activo;
        $this->grupos = $producto->grupos->map(fn ($grupo): array => [
            ...$grupo->only(['id', 'nombre', 'minimo', 'maximo']),
            'opciones' => $grupo->opciones->map->only(['id', 'nombre', 'costo_extra'])->all(),
        ])->all();
        $this->componentes = $producto->componentes->map->only(['variante_id', 'cantidad'])->all();
        $this->cargarLocal();
    }

    private function cargarLocal(): void
    {
        $local = $this->localElegido();
        $configuracion = $this->productoId === null ? null : ProductoLocal::where('local_id', $local->id)->where('producto_id', $this->productoId)->first();

        $this->resetErrorBag();
        $this->estacionId = $configuracion?->estacion_id;
        $this->disponible = $configuracion?->disponible ?? $this->productoId === null;

        // La app no usa cocina: la estación se pone sola y no se pregunta.
        if (Menu::soloApp()) {
            $this->estacionId ??= Estacion::where('local_id', $local->id)->where('activo', true)->orderBy('id')->value('id');
        }

        if ($this->productoId === null) {
            return;
        }

        $this->variantes = Variante::where('producto_id', $this->productoId)
            ->with(['precios' => fn ($query) => $query->where('local_id', $local->id)])
            ->orderBy('orden')
            ->orderBy('id')
            ->get()
            ->map(fn (Variante $variante): array => [
                ...$variante->only(['id', 'nombre', 'activo']),
                'precios' => [
                    ...$this->sinPrecios(),
                    ...$variante->precios->mapWithKeys(fn ($precio): array => [$precio->canal->value => $precio->precio])->all(),
                ],
            ])->all();
    }

    /**
     * Acepta coma decimal y trata los precios vacíos como "no se vende por ese canal".
     */
    private function normalizar(): void
    {
        $decimal = fn (mixed $valor): string => str_replace(',', '.', trim((string) $valor));

        foreach ($this->variantes as &$variante) {
            foreach (CanalVenta::cases() as $canal) {
                $precio = $decimal($variante['precios'][$canal->value] ?? '');
                $variante['precios'][$canal->value] = $precio === '' ? null : $precio;
            }
        }
        unset($variante);

        foreach ($this->grupos as &$grupo) {
            foreach ($grupo['opciones'] as &$opcion) {
                $opcion['costo_extra'] = $decimal($opcion['costo_extra'] ?? '') ?: '0';
            }
            unset($opcion);
        }
        unset($grupo);
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasLocal(Local $local, bool $esCombo): array
    {
        return [
            'disponible' => ['boolean'],
            'estacionId' => [
                Rule::requiredIf($this->disponible && ! $esCombo),
                'nullable',
                Rule::in(Estacion::where('local_id', $local->id)->where('activo', true)->pluck('id')->all()),
            ],
            'variantes' => ['required', 'array', 'min:1', 'max:20'],
            'variantes.*.id' => ['nullable', 'integer'],
            'variantes.*.precios.*' => ['nullable', 'decimal:0,2', 'gt:0', 'max:99999.99'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasComunes(Producto $producto, bool $esCombo, EmpresaActual $empresa): array
    {
        return [
            'tipo' => ['required', Rule::enum(TipoProducto::class)],
            'categoriaId' => ['required', Rule::in(Categoria::pluck('id')->all())],
            'nombre' => ['required', 'string', 'max:100', Rule::unique('productos', 'nombre')->where('empresa_id', $empresa->idObligatorio())->ignore($producto->id)],
            'nombreCorto' => ['nullable', 'string', 'max:30'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'sinonimos' => ['nullable', 'string', 'max:500'],
            'activo' => ['boolean'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'variantes.*.nombre' => ['required', 'string', 'max:40', 'distinct:ignore_case'],
            'variantes.*.activo' => ['boolean'],
            'grupos' => ['array', 'max:20'],
            'grupos.*.id' => ['nullable', 'integer'],
            'grupos.*.nombre' => ['required', 'string', 'max:60'],
            'grupos.*.minimo' => ['required', 'integer', 'min:0', 'max:20'],
            'grupos.*.maximo' => ['required', 'integer', 'min:1', 'max:20', 'gte:grupos.*.minimo'],
            'grupos.*.opciones' => ['required', 'array', 'min:1', 'max:50'],
            'grupos.*.opciones.*.id' => ['nullable', 'integer'],
            'grupos.*.opciones.*.nombre' => ['required', 'string', 'max:60'],
            'grupos.*.opciones.*.costo_extra' => ['required', 'decimal:0,2', 'min:0', 'max:99999.99'],
            'componentes' => [Rule::requiredIf($esCombo), 'array', 'max:20'],
            'componentes.*.variante_id' => ['required', 'integer', 'distinct', Rule::in(array_keys($this->variantesParaCombo()))],
            'componentes.*.cantidad' => ['required', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * Reglas que dependen de varios campos a la vez.
     */
    private function comprobarConjunto(Validator $validator, Local $local, bool $esCombo): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $activas = array_filter($this->variantes, fn (array $variante): bool => (bool) $variante['activo']);

        if ($activas === []) {
            $validator->errors()->add('variantes', 'Deja al menos una presentación activa.');
        } elseif ($this->disponible && array_filter(array_merge(...array_map(fn (array $variante): array => array_values($variante['precios']), array_values($activas)))) === []) {
            $validator->errors()->add('variantes', 'Pon al menos un precio para vender el producto en este local.');
        }

        foreach ($this->grupos as $indice => $grupo) {
            if ((int) $grupo['minimo'] > count($grupo['opciones'])) {
                $validator->errors()->add("grupos.{$indice}.minimo", 'El mínimo supera la cantidad de opciones.');
            }
        }

        if ($esCombo && $this->disponible) {
            $this->comprobarComponentes($validator, $local);
        }
    }

    private function comprobarComponentes(Validator $validator, Local $local): void
    {
        $sinEstacion = Variante::query()
            ->whereKey(array_column($this->componentes, 'variante_id'))
            ->whereDoesntHave('producto.configuraciones', fn ($query) => $query->where('local_id', $local->id)->whereNotNull('estacion_id'))
            ->with('producto')
            ->get()
            ->pluck('producto.nombre')
            ->unique();

        if ($sinEstacion->isNotEmpty()) {
            $validator->errors()->add('componentes', "Asigna antes una estación de {$local->nombre} a: {$sinEstacion->join(', ')}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function datosComunes(?string $rutaFoto): array
    {
        return [
            'categoria_id' => $this->categoriaId,
            'tipo' => TipoProducto::from($this->tipo),
            'nombre' => trim($this->nombre),
            'nombre_corto' => trim($this->nombreCorto) ?: null,
            'descripcion' => trim($this->descripcion) ?: null,
            'foto' => $rutaFoto,
            'activo' => $this->activo,
            // La base compara sin tildes ni mayúsculas: "ají" y "Aji" serían duplicados.
            'sinonimos' => collect(explode(',', $this->sinonimos))
                ->map(fn (string $texto): string => Str::limit(trim($texto), 60, ''))
                ->filter()
                ->unique(fn (string $texto): string => Str::lower(Str::ascii($texto)))
                ->values()
                ->all(),
            'grupos' => array_map(fn (array $grupo): array => [
                'id' => $grupo['id'],
                'nombre' => $grupo['nombre'],
                'minimo' => (int) $grupo['minimo'],
                'maximo' => (int) $grupo['maximo'],
                'opciones' => $grupo['opciones'],
            ], $this->grupos),
            'componentes' => array_map(fn (array $componente): array => [
                'variante_id' => (int) $componente['variante_id'],
                'cantidad' => (int) $componente['cantidad'],
            ], $this->componentes),
        ];
    }

    private function guardarFoto(Producto $producto, EmpresaActual $empresa, bool $puedeComun): ?string
    {
        if ($puedeComun && $this->foto !== null) {
            return $this->foto->store($empresa->rutaArchivo('productos'), 'local');
        }

        return $puedeComun && $this->quitarFoto ? null : $producto->foto;
    }

    /**
     * Variantes que pueden formar parte de un combo. Un combo no contiene a otro.
     *
     * @return array<int, string>
     */
    private function variantesParaCombo(): array
    {
        return Variante::query()
            ->where('activo', true)
            ->whereHas('producto', fn ($query) => $query->where('activo', true)->where('tipo', TipoProducto::Simple))
            ->with('producto')
            ->get()
            ->sortBy('producto.nombre')
            ->mapWithKeys(fn (Variante $variante): array => [$variante->id => "{$variante->producto->nombre} · {$variante->nombre}"])
            ->all();
    }

    /**
     * @return array<string, null>
     */
    private function sinPrecios(): array
    {
        return array_fill_keys(array_column(CanalVenta::cases(), 'value'), null);
    }

    /**
     * @return array{id: null, nombre: string, costo_extra: string}
     */
    private function opcionVacia(): array
    {
        return ['id' => null, 'nombre' => '', 'costo_extra' => '0.00'];
    }
};
?>

@php($caja = 'control w-full')

<main class="pantalla pantalla-angosta">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="titulo">{{ $producto?->nombre ?? 'Nuevo producto' }}</h1>
        <a href="{{ route('admin.carta', ['local' => $localId]) }}" class="py-2 enlace">Volver a la carta</a>
    </div>

    <form wire:submit="guardar" class="flex flex-col gap-6">
        @if ($puedeComun)
            <section class="flex flex-col gap-4 tarjeta p-5">
                <h2 class="subtitulo">Datos del producto</h2>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-campo nombre="nombre" etiqueta="Nombre" />
                    @unless (Menu::soloApp())
                        <x-campo nombre="nombreCorto" etiqueta="Nombre corto" ayuda="Para la comanda y los botones. Opcional." maxlength="30" />
                    @endunless
                    <x-campo nombre="categoriaId" etiqueta="Categoría">
                        <select id="categoriaId" wire:model="categoriaId" class="{{ $caja }}">
                            @foreach ($categorias as $categoria)
                                <option value="{{ $categoria->id }}">{{ $categoria->nombre }}</option>
                            @endforeach
                        </select>
                    </x-campo>
                    <x-campo nombre="tipo" etiqueta="Tipo">
                        <select id="tipo" wire:model.live="tipo" class="{{ $caja }}" @disabled($producto)>
                            @foreach (App\Enums\TipoProducto::cases() as $opcion)
                                <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                            @endforeach
                        </select>
                    </x-campo>
                </div>

                <x-campo nombre="descripcion" etiqueta="Descripción">
                    <textarea id="descripcion" wire:model="descripcion" rows="2" class="control p-3"></textarea>
                </x-campo>

                <x-campo nombre="sinonimos" etiqueta="Otros nombres para buscarlo" placeholder="brasa, pollito" ayuda="Separados por comas." />

                <div x-data="{ subiendo: false, error: '' }" class="flex flex-col gap-1">
                    <label for="foto" class="text-sm font-medium">Foto</label>
                    <div class="flex flex-wrap items-center gap-4">
                        @if ($foto && ! $errors->has('foto'))
                            <img src="{{ $foto->temporaryUrl() }}" alt="Foto nueva" class="size-20 rounded-lg object-cover">
                        @elseif ($producto?->foto && ! $quitarFoto)
                            <img src="{{ $producto->urlFoto() }}" alt="Foto actual" class="size-20 rounded-lg object-cover">
                        @endif
                        <input id="foto" type="file" accept="image/jpeg,image/png,image/webp" x-bind:disabled="subiendo"
                            x-on:change="
                                const archivo = $event.target.files[0];
                                if (! archivo) return;
                                subiendo = true; error = '';
                                try {
                                    const foto = await reducirFoto(archivo);
                                    await new Promise((listo, fallo) => $wire.upload('foto', foto, listo, fallo));
                                } catch { error = 'No se pudo leer la foto. Prueba con otra imagen.'; }
                                subiendo = false;
                            ">
                        @if ($producto?->foto && ! $foto)
                            <label class="flex min-h-11 items-center gap-2"><input type="checkbox" wire:model.live="quitarFoto" class="size-5"> Quitar foto</label>
                        @endif
                    </div>
                    <p x-show="subiendo" class="text-sm text-tinta-suave">Subiendo…</p>
                    <p x-show="error" x-text="error" class="text-sm text-peligro" role="alert"></p>
                    @error('foto')
                        <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <label class="flex min-h-11 items-center gap-3">
                    <input type="checkbox" wire:model="activo" class="size-5"> Producto activo en la empresa
                </label>
            </section>
        @endif

        <section class="flex flex-col gap-4 tarjeta p-5">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <h2 class="subtitulo">Venta en {{ $local->nombre }}</h2>
                @if ($producto)
                    <x-selector-local :locales="$opcionesLocales" />
                @endif
            </div>

            <label class="flex min-h-11 items-center gap-3">
                <input type="checkbox" wire:model="disponible" class="size-5"> Se vende en este local
            </label>

            @if ($tipo === 'simple' && ! Menu::soloApp())
                <x-campo nombre="estacionId" etiqueta="Estación que lo prepara">
                    <select id="estacionId" wire:model="estacionId" class="{{ $caja }}">
                        <option value="">Elige una estación</option>
                        @foreach ($estaciones as $estacion)
                            <option value="{{ $estacion->id }}">{{ $estacion->nombre }}</option>
                        @endforeach
                    </select>
                </x-campo>
            @endif

            <div class="flex flex-col gap-3">
                <p class="text-sm text-tinta-suave">Presentaciones y precios en soles. Deja vacío el precio de un canal para no venderlo ahí.</p>

                @foreach ($variantes as $i => $variante)
                    <fieldset wire:key="variante-{{ $variante['id'] ?? 'n'.$i }}" class="grid grid-cols-3 items-end gap-3 border-t border-borde pt-3 sm:grid-cols-6">
                        <label class="col-span-3 text-sm sm:col-span-2">Presentación
                            <input type="text" wire:model="variantes.{{ $i }}.nombre" placeholder="1/4" @disabled(! $puedeComun) class="{{ $caja }}">
                        </label>
                        @foreach (App\Enums\CanalVenta::cases() as $canal)
                            @continue ($canal === App\Enums\CanalVenta::Delivery && Menu::soloApp())
                            <label class="text-sm">{{ $canal->etiqueta() }}
                                <input type="text" inputmode="decimal" id="precio-{{ $i }}-{{ $canal->value }}" wire:model="variantes.{{ $i }}.precios.{{ $canal->value }}" class="{{ $caja }}">
                            </label>
                        @endforeach
                        @if ($puedeComun)
                            @if ($variante['id'])
                                <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" wire:model="variantes.{{ $i }}.activo" class="size-5"> Activa</label>
                            @elseif (count($variantes) > 1)
                                <x-boton type="button" tipo="secundario" wire:click="quitarVariante({{ $i }})">Quitar</x-boton>
                            @endif
                        @endif
                        @foreach ($errors->get("variantes.{$i}.*") as $mensajes)
                            <p class="col-span-full text-sm text-peligro" role="alert">{{ $mensajes[0] }}</p>
                        @endforeach
                    </fieldset>
                @endforeach

                @error('variantes')
                    <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
                @enderror

                @if ($puedeComun && $tipo === 'simple')
                    <div><x-boton type="button" tipo="secundario" wire:click="agregarVariante">Agregar presentación</x-boton></div>
                @endif
            </div>
        </section>

        @if ($puedeComun && $tipo === 'combo')
            <section class="flex flex-col gap-4 tarjeta p-5">
                <h2 class="subtitulo">Qué incluye el combo</h2>
                @foreach ($componentes as $i => $componente)
                    <div wire:key="componente-{{ $i }}" class="flex flex-wrap items-end gap-3">
                        <label class="grow text-sm">Producto
                            <select wire:model="componentes.{{ $i }}.variante_id" class="{{ $caja }}">
                                <option value="">Elige un producto</option>
                                @foreach ($variantesParaCombo as $id => $etiqueta)
                                    <option value="{{ $id }}">{{ $etiqueta }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="w-24 text-sm">Cantidad
                            <input type="number" min="1" wire:model="componentes.{{ $i }}.cantidad" class="{{ $caja }}">
                        </label>
                        <x-boton type="button" tipo="secundario" wire:click="quitarComponente({{ $i }})">Quitar</x-boton>
                        @foreach ($errors->get("componentes.{$i}.*") as $mensajes)
                            <p class="w-full text-sm text-peligro" role="alert">{{ $mensajes[0] }}</p>
                        @endforeach
                    </div>
                @endforeach
                @error('componentes')
                    <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
                @enderror
                <div><x-boton type="button" tipo="secundario" wire:click="agregarComponente">Agregar al combo</x-boton></div>
            </section>
        @endif

        @if ($puedeComun && $tipo === 'simple')
            <section class="flex flex-col gap-4 tarjeta p-5">
                <div>
                    <h2 class="subtitulo">Opciones y extras</h2>
                    <p class="text-sm text-tinta-suave">Con mínimo 1 hay que elegir (pecho o pierna). Con mínimo 0 son extras.</p>
                </div>

                @foreach ($grupos as $g => $grupo)
                    <fieldset wire:key="grupo-{{ $grupo['id'] ?? 'n'.$g }}" class="flex flex-col gap-3 rounded-lg border border-borde p-4">
                        <div class="flex flex-wrap items-end gap-3">
                            <label class="grow text-sm">Grupo
                                <input type="text" wire:model="grupos.{{ $g }}.nombre" placeholder="Parte" class="{{ $caja }}">
                            </label>
                            <label class="w-20 text-sm">Mínimo
                                <input type="number" min="0" wire:model="grupos.{{ $g }}.minimo" class="{{ $caja }}">
                            </label>
                            <label class="w-20 text-sm">Máximo
                                <input type="number" min="1" wire:model="grupos.{{ $g }}.maximo" class="{{ $caja }}">
                            </label>
                            <x-boton type="button" tipo="secundario" wire:click="quitarGrupo({{ $g }})">Quitar grupo</x-boton>
                        </div>

                        @foreach ($grupo['opciones'] as $o => $opcion)
                            <div wire:key="opcion-{{ $g }}-{{ $opcion['id'] ?? 'n'.$o }}" class="flex flex-wrap items-end gap-3">
                                <label class="grow text-sm">Opción
                                    <input type="text" wire:model="grupos.{{ $g }}.opciones.{{ $o }}.nombre" placeholder="Pecho" class="{{ $caja }}">
                                </label>
                                <label class="w-28 text-sm">Costo extra
                                    <input type="text" inputmode="decimal" wire:model="grupos.{{ $g }}.opciones.{{ $o }}.costo_extra" class="{{ $caja }}">
                                </label>
                                @if (count($grupo['opciones']) > 1)
                                    <x-boton type="button" tipo="secundario" wire:click="quitarOpcion({{ $g }}, {{ $o }})">Quitar</x-boton>
                                @endif
                            </div>
                        @endforeach

                        @foreach ($errors->get("grupos.{$g}.*") as $mensajes)
                            <p class="text-sm text-peligro" role="alert">{{ $mensajes[0] }}</p>
                        @endforeach

                        <div><x-boton type="button" tipo="secundario" wire:click="agregarOpcion({{ $g }})">Agregar opción</x-boton></div>
                    </fieldset>
                @endforeach

                <div><x-boton type="button" tipo="secundario" wire:click="agregarGrupo">Agregar grupo</x-boton></div>
            </section>
        @endif

        @if ($errors->any())
            <x-tostada tipo="peligro">No se guardó: revisa los campos marcados.</x-tostada>
        @endif

        <div><x-boton wire:loading.attr="disabled">Guardar producto</x-boton></div>
    </form>
</main>
