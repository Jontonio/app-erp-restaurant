<?php

namespace App\Livewire\Concerns;

use App\Enums\DocumentoIdentidad;
use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Campos del componente datos-comprobante: qué documento se da y a quién.
 */
trait PideDatosCliente
{
    public string $clienteNombre = '';

    public string $clienteDocumento = '';

    public string $clienteDireccion = '';

    /** Boleta, factura o nota de venta (App\Enums\TipoDocumento). */
    public string $documento = 'nota_venta';

    /** Documento de quien pide boleta (App\Enums\DocumentoIdentidad). */
    public string $clienteTipo = '0';

    /** El nombre y la dirección se llenaron solos, de un comprobante anterior. */
    #[Locked]
    public bool $clienteRecordado = false;

    public function updatedDocumento(): void
    {
        $this->resetErrorBag();
        $this->recordarCliente();
    }

    public function updatedClienteTipo(): void
    {
        $this->resetErrorBag();
        $this->recordarCliente();
    }

    public function updatedClienteDocumento(): void
    {
        $this->recordarCliente();
    }

    /**
     * @return array<string, mixed>
     */
    protected function reglasDelDocumento(): array
    {
        return [
            'documento' => ['required', Rule::in([TipoDocumento::NotaVenta->value, TipoDocumento::Boleta->value, TipoDocumento::Factura->value])],
            'clienteTipo' => ['required', Rule::enum(DocumentoIdentidad::class)],
            'clienteDocumento' => ['nullable', 'string', 'max:15'],
            'clienteNombre' => ['nullable', 'string', 'max:200'],
            'clienteDireccion' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * Datos de quien compra, sin lo que quedó escrito en campos que ya no se ven.
     *
     * @return array{tipo: DocumentoIdentidad, numero: string, nombre: string, direccion: string}
     */
    protected function cliente(): array
    {
        $esFactura = $this->documento === TipoDocumento::Factura->value;
        $esNota = $this->documento === TipoDocumento::NotaVenta->value;
        $tipo = $esFactura ? DocumentoIdentidad::Ruc : (DocumentoIdentidad::tryFrom($this->clienteTipo) ?? DocumentoIdentidad::Ninguno);

        return [
            'tipo' => $tipo,
            'numero' => $tipo === DocumentoIdentidad::Ninguno && ! $esNota ? '' : mb_strtoupper(trim($this->clienteDocumento)),
            'nombre' => trim($this->clienteNombre),
            'direccion' => $esFactura ? trim($this->clienteDireccion) : '',
        ];
    }

    /**
     * Llena el nombre con el del último comprobante de ese documento. Si el número cambia
     * a uno desconocido, quita lo que llenó: no debe quedar el nombre de otro cliente.
     */
    protected function recordarCliente(): void
    {
        $cliente = $this->cliente();
        $anterior = $cliente['numero'] !== '' && $cliente['tipo'] !== DocumentoIdentidad::Ninguno && $cliente['tipo']->acepta($cliente['numero'])
            ? Comprobante::where('cliente_numero', $cliente['numero'])->where('cliente_tipo', $cliente['tipo'])->latest('id')->first(['id', 'cliente_nombre', 'cliente_direccion'])
            : null;

        if ($anterior !== null) {
            $this->clienteNombre = $anterior->cliente_nombre;
            $this->clienteDireccion = (string) $anterior->cliente_direccion;
            $this->clienteRecordado = true;
        } elseif ($this->clienteRecordado) {
            $this->reset('clienteNombre', 'clienteDireccion', 'clienteRecordado');
        }
    }
}
