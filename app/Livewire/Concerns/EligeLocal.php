<?php

namespace App\Livewire\Concerns;

use App\Models\Local;
use App\Services\Acceso\LocalesDeTrabajo;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Url;

/**
 * Pantallas que trabajan sobre un local. El id llega del navegador, por eso se
 * comprueba en cada petición contra los locales del usuario.
 */
trait EligeLocal
{
    #[Url(as: 'local')]
    public ?int $localId = null;

    public function mountEligeLocal(): void
    {
        $this->localId ??= $this->locales()->first()?->id;
    }

    /**
     * @return Collection<int, Local>
     */
    protected function locales(): Collection
    {
        return app(LocalesDeTrabajo::class)->de(auth()->user());
    }

    protected function localElegido(): Local
    {
        $locales = $this->locales();
        // El mount() del componente se ejecuta antes que el de este trait.
        $this->localId ??= $locales->first()?->id;

        return $locales->find($this->localId) ?? abort(403, 'No tienes acceso a ese local.');
    }
}
