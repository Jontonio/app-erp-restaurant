<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Detalle de los pedidos. Nombres y precios se copian al vender: cambiar la carta
 * no altera lo ya pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('telefono', 15);
            $table->string('nombre', 80);
            $table->string('direccion', 200)->nullable();
            $table->string('referencia', 200)->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'telefono']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->unsignedBigInteger('cliente_id')->nullable();
            $table->string('cliente_nombre', 80)->nullable();
            $table->string('cliente_telefono', 15)->nullable();
            $table->string('direccion', 200)->nullable();
            $table->string('referencia', 200)->nullable();
            $table->unsignedBigInteger('repartidor_id')->nullable();

            $table->foreign(['empresa_id', 'cliente_id'])->references(['empresa_id', 'id'])->on('clientes');
            $table->foreign(['empresa_id', 'repartidor_id'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('envios', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('pedido_id');
            $table->unsignedBigInteger('user_id');
            $table->uuid('clave_idempotencia');
            $table->timestamps();

            // Impide que un reenvío de la tableta registre dos veces el mismo pedido.
            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id', 'pedido_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedidos');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('pedido_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('pedido_id');
            $table->unsignedBigInteger('envio_id');
            $table->unsignedBigInteger('item_padre_id')->nullable();
            $table->unsignedBigInteger('producto_id');
            $table->unsignedBigInteger('variante_id');
            $table->unsignedBigInteger('estacion_id')->nullable();
            $table->string('nombre', 100);
            $table->string('variante', 40);
            $table->unsignedSmallInteger('cantidad');
            $table->decimal('precio', 10, 2)->default(0);
            $table->decimal('importe', 10, 2)->default(0);
            $table->string('nota', 120)->nullable();
            $table->string('estado', 20);
            $table->timestamp('preparacion_at')->nullable();
            $table->timestamp('listo_at')->nullable();
            $table->timestamp('anulado_at')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['estacion_id', 'estado']);
            $table->foreign(['empresa_id', 'local_id', 'pedido_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedidos');
            $table->foreign(['empresa_id', 'local_id', 'envio_id'])->references(['empresa_id', 'local_id', 'id'])->on('envios');
            $table->foreign(['empresa_id', 'local_id', 'item_padre_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
            $table->foreign(['empresa_id', 'local_id', 'estacion_id'])->references(['empresa_id', 'local_id', 'id'])->on('estaciones');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
            $table->foreign(['empresa_id', 'variante_id'])->references(['empresa_id', 'id'])->on('variantes');
        });

        Schema::create('pedido_item_opciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('pedido_item_id');
            $table->string('grupo', 60);
            $table->string('nombre', 60);
            $table->decimal('costo', 10, 2)->default(0);

            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
        });

        Schema::create('anulaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('pedido_item_id');
            $table->string('motivo', 200);
            $table->string('estado_previo', 20);
            $table->unsignedBigInteger('solicitado_por');
            $table->unsignedBigInteger('autorizado_por');
            $table->timestamps();

            $table->unique('pedido_item_id');
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
            $table->foreign(['empresa_id', 'solicitado_por'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'autorizado_por'])->references(['empresa_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        foreach (['anulaciones', 'pedido_item_opciones', 'pedido_items', 'envios'] as $tabla) {
            Schema::dropIfExists($tabla);
        }

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropForeign(['empresa_id', 'cliente_id']);
            $table->dropForeign(['empresa_id', 'repartidor_id']);
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropColumn(['cliente_id', 'cliente_nombre', 'cliente_telefono', 'direccion', 'referencia', 'repartidor_id']);
        });

        Schema::dropIfExists('clientes');
    }
};
