<?php

namespace App\Http\Requests;

use App\Enums\CanalVenta;
use App\Models\Pedido;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EnviarPedidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Un pedido que no existe o un canal inválido se rechazan después, con su propio error.
        $canal = $this->filled('pedido_id')
            ? Pedido::find($this->integer('pedido_id'))?->canal
            : $this->enum('canal', CanalVenta::class);

        return Gate::allows('tomar-pedido', $canal ?? CanalVenta::Llevar);
    }

    /**
     * Los pedidos de salón se abren desde el plano de mesas, no aquí.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $esDelivery = $this->input('canal') === CanalVenta::Delivery->value;

        return [
            'clave' => ['required', 'uuid'],
            'pedido_id' => ['nullable', 'integer'],
            'local_id' => ['exclude_with:pedido_id', 'required', 'integer'],
            'canal' => ['exclude_with:pedido_id', 'required', Rule::in([CanalVenta::Llevar->value, CanalVenta::Delivery->value])],
            'cliente' => ['exclude_with:pedido_id', 'required', 'array'],
            'cliente.nombre' => ['exclude_with:pedido_id', 'required', 'string', 'max:80'],
            'cliente.telefono' => ['exclude_with:pedido_id', Rule::requiredIf($esDelivery), 'nullable', 'digits_between:6,15'],
            'cliente.direccion' => ['exclude_with:pedido_id', Rule::requiredIf($esDelivery), 'nullable', 'string', 'max:200'],
            'cliente.referencia' => ['exclude_with:pedido_id', 'nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:60'],
            'items.*.variante_id' => ['required', 'integer'],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.nota' => ['nullable', 'string', 'max:120'],
            'items.*.opciones' => ['array', 'list', 'max:50'],
            'items.*.opciones.*' => ['integer'],
            'items.*.componentes' => ['array', 'list', 'max:20'],
            'items.*.componentes.*.variante_id' => ['required', 'integer'],
            'items.*.componentes.*.opciones' => ['array', 'list', 'max:50'],
            'items.*.componentes.*.opciones.*' => ['integer'],
        ];
    }
}
