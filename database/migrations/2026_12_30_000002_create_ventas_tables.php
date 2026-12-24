<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ventas y pagos. La venta queda separada del pedido: una cuenta puede terminar en
 * varias ventas, y cada venta copia descripciones y precios al momento de cobrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            // Porcentaje que un cajero puede descontar sin la autorización de un administrador.
            $table->decimal('descuento_maximo_cajero', 5, 2)->default(10);
        });

        Schema::table('pedidos', function (Blueprint $table) {
            // Suma de lo cubierto por ventas, antes de descuentos.
            $table->decimal('cobrado', 10, 2)->default(0);
            // Cómo se está dividiendo la cuenta: por platos o por montos. No se mezclan.
            $table->string('division', 10)->nullable();
        });

        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('caja_id')->nullable();
            $table->string('tipo_documento', 20);
            $table->char('serie', 4);
            $table->unsignedInteger('ultimo_numero')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'tipo_documento', 'serie']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'local_id', 'caja_id'])->references(['empresa_id', 'local_id', 'id'])->on('cajas');
        });

        Schema::create('ventas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('caja_id');
            $table->unsignedBigInteger('turno_id');
            $table->unsignedBigInteger('pedido_id');
            $table->unsignedBigInteger('serie_id');
            $table->string('tipo_documento', 20);
            $table->char('serie', 4);
            $table->unsignedInteger('numero');
            $table->unsignedBigInteger('user_id');
            $table->decimal('subtotal', 10, 2);
            $table->decimal('descuento', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            $table->string('descuento_motivo', 200)->nullable();
            $table->unsignedBigInteger('descuento_autorizado_por')->nullable();
            $table->string('cliente_nombre', 100)->nullable();
            $table->string('cliente_documento', 15)->nullable();
            $table->string('estado', 20)->default('emitida');
            $table->uuid('clave_idempotencia');
            $table->timestamps();

            $table->unique(['serie_id', 'numero']);
            // Un doble toque en "Cobrar" no registra dos ventas.
            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['local_id', 'created_at']);
            $table->foreign(['empresa_id', 'local_id', 'caja_id'])->references(['empresa_id', 'local_id', 'id'])->on('cajas');
            $table->foreign(['empresa_id', 'local_id', 'turno_id'])->references(['empresa_id', 'local_id', 'id'])->on('turnos_caja');
            $table->foreign(['empresa_id', 'local_id', 'pedido_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedidos');
            $table->foreign(['empresa_id', 'local_id', 'serie_id'])->references(['empresa_id', 'local_id', 'id'])->on('series');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'descuento_autorizado_por'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('venta_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('venta_id');
            // Nulo en las partes por monto, que no corresponden a un plato.
            $table->unsignedBigInteger('pedido_item_id')->nullable();
            $table->string('descripcion', 200);
            $table->unsignedSmallInteger('cantidad');
            $table->decimal('precio', 10, 2);
            $table->decimal('importe', 10, 2);

            $table->foreign(['empresa_id', 'local_id', 'venta_id'])->references(['empresa_id', 'local_id', 'id'])->on('ventas');
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
        });

        Schema::create('pagos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('venta_id');
            $table->unsignedBigInteger('turno_id');
            // efectivo, tarjeta, yape o plin (App\Enums\MedioPago).
            $table->string('medio', 20);
            // Lo que este medio paga de la venta.
            $table->decimal('monto', 10, 2);
            // Solo en efectivo: lo que entregó el cliente y su vuelto.
            $table->decimal('recibido', 10, 2)->nullable();
            $table->decimal('vuelto', 10, 2)->default(0);
            $table->string('referencia', 40)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['turno_id', 'medio']);
            $table->foreign(['empresa_id', 'local_id', 'venta_id'])->references(['empresa_id', 'local_id', 'id'])->on('ventas');
            $table->foreign(['empresa_id', 'local_id', 'turno_id'])->references(['empresa_id', 'local_id', 'id'])->on('turnos_caja');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos');
        Schema::dropIfExists('venta_items');
        Schema::dropIfExists('ventas');
        Schema::dropIfExists('series');

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropColumn(['cobrado', 'division']);
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('descuento_maximo_cajero');
        });
    }
};
