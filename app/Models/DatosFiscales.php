<?php

namespace App\Models;

use App\Exceptions\FacturacionRechazada;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Domicilio fiscal y claves de emisión de la empresa. Va aparte de Empresa para no
 * cargar los secretos en cada petición.
 */
#[Fillable([
    'direccion', 'ubigeo', 'departamento', 'provincia', 'distrito', 'sol_usuario', 'sol_clave',
    'certificado', 'certificado_titular', 'certificado_con_ruc', 'certificado_vence_at',
])]
#[Hidden(['sol_usuario', 'sol_clave', 'certificado'])]
class DatosFiscales extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'datos_fiscales';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sol_usuario' => 'encrypted',
            'sol_clave' => 'encrypted',
            'certificado' => 'encrypted',
            'certificado_con_ruc' => 'boolean',
            'certificado_vence_at' => 'datetime',
        ];
    }

    /**
     * "Av. Uno 123, Lima, Lima, Lima"
     */
    public function domicilio(): string
    {
        return collect([$this->direccion, $this->distrito, $this->provincia, $this->departamento])->filter()->join(', ');
    }

    /**
     * Los de la empresa activa, guardados o por llenar.
     */
    public static function actuales(): self
    {
        return self::query()->firstOrNew();
    }

    /**
     * Los de la empresa activa, si alcanzan para firmar.
     *
     * @throws FacturacionRechazada
     */
    public static function paraEmitir(): self
    {
        $datos = self::actuales();

        if (blank($datos->direccion) || blank($datos->ubigeo)) {
            throw new FacturacionRechazada('Falta el domicilio fiscal de la empresa.');
        }

        if (blank($datos->certificado) || $datos->certificado_vence_at->isPast()) {
            throw new FacturacionRechazada('Falta un certificado digital vigente.');
        }

        return $datos;
    }
}
