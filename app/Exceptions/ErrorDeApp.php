<?php

namespace App\Exceptions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Rechazo que entiende la app móvil: un código fijo para el programa y un mensaje para la persona.
 */
class ErrorDeApp extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(public int $estado, public string $codigo, string $mensaje, public array $extra = [])
    {
        parent::__construct($mensaje);
    }

    /**
     * Traduce cualquier error de la API de la app. Un fallo inesperado no revela detalles.
     */
    public static function desde(Throwable $e): self
    {
        return match (true) {
            $e instanceof self => $e,
            $e instanceof ValidationException => new self(422, 'datos_invalidos', $e->getMessage()),
            $e instanceof PedidoRechazado, $e instanceof StockRechazado => new self(409, 'pedido_rechazado', $e->getMessage()),
            $e instanceof CajaRechazada => new self(409, 'caja_rechazada', $e->getMessage()),
            $e instanceof FacturacionRechazada => new self(409, 'facturacion_rechazada', $e->getMessage()),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => new self(404, 'no_existe', 'No se encontró lo que buscaba.'),
            $e instanceof HttpExceptionInterface => new self($e->getStatusCode(), 'rechazado', $e->getStatusCode() === 429
                ? 'Demasiados intentos. Espere un momento.'
                : 'No se pudo atender el pedido.'),
            default => new self(500, 'error_interno', 'El servidor no pudo atender el pedido. Intente de nuevo.'),
        };
    }

    public function render(): JsonResponse
    {
        return response()->json(['codigo' => $this->codigo, 'mensaje' => $this->getMessage(), ...$this->extra], $this->estado);
    }
}
