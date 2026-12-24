<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock simple por local. El saldo de cada existencia es siempre la suma de sus
 * movimientos: los movimientos solo se insertan y la base de datos rechaza cambiarlos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            // porcion_dia, fraccion, unidad o sin_control (App\Enums\TipoControlStock).
            $table->string('control_stock', 20)->default('sin_control');
        });

        Schema::table('variantes', function (Blueprint $table) {
            // Cuánto gasta del stock del producto: octavos en fracción (1/4 = 2), 1 en los demás.
            $table->unsignedSmallInteger('consumo_stock')->default(1);
        });

        Schema::table('pedido_items', function (Blueprint $table) {
            // Copia al enviar: lo que este ítem reservó o consumió, aunque luego cambie la carta.
            $table->string('control_stock', 20)->nullable();
            $table->unsignedInteger('unidades_stock')->nullable();
        });

        Schema::create('existencias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('producto_id');
            $table->integer('saldo')->default(0);
            // Enviado a cocina y todavía no preparado.
            $table->unsignedInteger('reservado')->default(0);
            $table->timestamps();

            $table->unique(['local_id', 'producto_id']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
        });

        Schema::create('movimientos_stock', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('producto_id');
            $table->string('tipo', 20);
            // Con signo: lo que suma o resta al saldo.
            $table->integer('cantidad');
            // Saldo después de este movimiento, para leer el kardex sin recalcular.
            $table->integer('saldo');
            $table->string('motivo', 200)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('pedido_item_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['local_id', 'producto_id', 'id']);
            $table->index(['local_id', 'tipo', 'created_at']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
        });

        Schema::create('conteos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('producto_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('teorico');
            $table->unsignedInteger('contado');
            $table->integer('diferencia');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['local_id', 'created_at']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        $rechazo = match (DB::getDriverName()) {
            'mysql', 'mariadb' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de stock no se pueden modificar'",
            'sqlite' => "BEGIN SELECT RAISE(ABORT, 'Los movimientos de stock no se pueden modificar'); END",
        };

        foreach (['UPDATE', 'DELETE'] as $operacion) {
            $nombre = 'movimientos_stock_sin_'.strtolower($operacion);
            DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$operacion} ON movimientos_stock FOR EACH ROW {$rechazo}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('conteos');
        Schema::dropIfExists('movimientos_stock');
        Schema::dropIfExists('existencias');

        Schema::table('pedido_items', function (Blueprint $table) {
            $table->dropColumn(['control_stock', 'unidades_stock']);
        });

        Schema::table('variantes', function (Blueprint $table) {
            $table->dropColumn('consumo_stock');
        });

        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('control_stock');
        });
    }
};
