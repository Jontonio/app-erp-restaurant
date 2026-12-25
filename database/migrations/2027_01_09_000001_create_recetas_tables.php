<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recetas: qué insumos gasta vender una presentación, producir un pollo o una porción, o
 * hacer una preparación (salsa, aderezo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insumos', function (Blueprint $table) {
            // Solo en preparaciones: cuánto sale de hacer su receta una vez.
            $table->unsignedBigInteger('rinde')->nullable()->after('unidad');
        });

        Schema::table('existencias_insumos', function (Blueprint $table) {
            // Lo que gastarán los platos enviados a cocina que aún no se preparan.
            $table->unsignedBigInteger('reservado')->default(0)->after('saldo');
        });

        Schema::table('locales', function (Blueprint $table) {
            $table->boolean('bloquea_sin_insumos')->default(false);
        });

        Schema::create('receta_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            // De quién es la receta: solo uno de los tres.
            $table->unsignedBigInteger('variante_id')->nullable();
            $table->unsignedBigInteger('producto_id')->nullable();
            $table->unsignedBigInteger('preparacion_id')->nullable();
            $table->unsignedBigInteger('insumo_id');
            $table->unsignedBigInteger('cantidad');

            $table->unique(['variante_id', 'insumo_id']);
            $table->unique(['producto_id', 'insumo_id']);
            $table->unique(['preparacion_id', 'insumo_id']);
            $table->foreign(['empresa_id', 'variante_id'])->references(['empresa_id', 'id'])->on('variantes');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
            $table->foreign(['empresa_id', 'preparacion_id'])->references(['empresa_id', 'id'])->on('insumos');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
        });

        // Lo que gasta cada plato con la receta vigente al enviarlo, por toda su cantidad.
        Schema::create('pedido_item_insumos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('pedido_item_id');
            $table->unsignedBigInteger('insumo_id');
            $table->unsignedBigInteger('cantidad');

            $table->unique(['pedido_item_id', 'insumo_id']);
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
        });

        Schema::table('movimientos_insumos', function (Blueprint $table) {
            $table->unsignedBigInteger('pedido_item_id')->nullable()->after('user_id');
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_insumos', function (Blueprint $table) {
            $table->dropForeign(['empresa_id', 'local_id', 'pedido_item_id']);
            $table->dropColumn('pedido_item_id');
        });

        Schema::dropIfExists('pedido_item_insumos');
        Schema::dropIfExists('receta_items');
        Schema::table('locales', fn (Blueprint $table) => $table->dropColumn('bloquea_sin_insumos'));
        Schema::table('existencias_insumos', fn (Blueprint $table) => $table->dropColumn('reservado'));
        Schema::table('insumos', fn (Blueprint $table) => $table->dropColumn('rinde'));
    }
};
