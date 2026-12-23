<?php

namespace App\Support;

use App\Exceptions\SinEmpresaActiva;
use App\Models\Empresa;
use Closure;
use Illuminate\Support\Facades\Context;

/**
 * Empresa activa de la petición o del trabajo en cola.
 *
 * El id vive en Context, que Laravel copia a cada trabajo encolado y
 * restaura al procesarlo.
 */
class EmpresaActual
{
    private const CLAVE = 'empresa_id';

    public function id(): ?int
    {
        return Context::getHidden(self::CLAVE);
    }

    /**
     * @throws SinEmpresaActiva
     */
    public function idObligatorio(): int
    {
        return $this->id() ?? throw new SinEmpresaActiva;
    }

    public function establecer(Empresa $empresa): void
    {
        Context::addHidden(self::CLAVE, (int) $empresa->getKey());
    }

    public function olvidar(): void
    {
        Context::forgetHidden(self::CLAVE);
    }

    /**
     * Ejecuta el callback como la empresa dada y restaura la anterior al terminar.
     *
     * No devuelvas un dispatch() desde el callback: Laravel encola al destruir ese
     * objeto, y si sale del callback el trabajo se encola sin la empresa.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function ejecutarComo(Empresa $empresa, Closure $callback): mixed
    {
        $anterior = $this->id();
        $this->establecer($empresa);

        try {
            return $callback();
        } finally {
            if ($anterior === null) {
                $this->olvidar();
            } else {
                Context::addHidden(self::CLAVE, $anterior);
            }
        }
    }

    public function claveCache(string $clave): string
    {
        return "empresa:{$this->idObligatorio()}:{$clave}";
    }

    public function rutaArchivo(string $ruta): string
    {
        return "empresas/{$this->idObligatorio()}/".ltrim($ruta, '/');
    }

    public function canal(string $canal): string
    {
        return "empresa.{$this->idObligatorio()}.{$canal}";
    }
}
