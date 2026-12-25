<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recetas: qué insumos gasta cada presentación al venderse, cada preparación (salsa,
 * aderezo) por lo que rinde, y cada producto al producirse (pollo crudo a pollo listo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preparaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 100);
            // En qué se mide al usarla en otra receta. Lo que rinde una tanda va en su receta.
            $table->string('unidad', 20);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::create('recetas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            // Una de las tres: lo que gasta una presentación, una preparación o una producción.
            $table->unsignedBigInteger('variante_id')->nullable()->unique();
            $table->unsignedBigInteger('preparacion_id')->nullable()->unique();
            $table->unsignedBigInteger('producto_id')->nullable()->unique();
            // Para cuánto alcanzan las cantidades: 1 plato, la tanda de la preparación,
            // o las unidades de stock que salen al producir (8 octavos son un pollo).
            $table->unsignedBigInteger('rinde')->default(1);
            $table->timestamps();

            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'variante_id'])->references(['empresa_id', 'id'])->on('variantes');
            $table->foreign(['empresa_id', 'preparacion_id'])->references(['empresa_id', 'id'])->on('preparaciones');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
        });

        Schema::create('receta_lineas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('receta_id');
            // Uno de los dos: un insumo o una preparación.
            $table->unsignedBigInteger('insumo_id')->nullable();
            $table->unsignedBigInteger('preparacion_id')->nullable();
            // En la unidad menor del insumo o de la preparación.
            $table->unsignedBigInteger('cantidad');

            $table->foreign(['empresa_id', 'receta_id'])->references(['empresa_id', 'id'])->on('recetas')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
            $table->foreign(['empresa_id', 'preparacion_id'])->references(['empresa_id', 'id'])->on('preparaciones');
        });

        // Lo que gasta cada plato enviado, copiado al enviarlo: cambiar la receta después
        // no cambia lo que ya está en cocina.
        Schema::create('pedido_item_insumos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('pedido_item_id');
            $table->unsignedBigInteger('insumo_id');
            // Por cada unidad del ítem: separar un ítem al anular en parte no la cambia.
            $table->unsignedBigInteger('por_unidad');

            $table->unique(['pedido_item_id', 'insumo_id']);
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
        });

        Schema::table('existencias_insumos', function (Blueprint $table) {
            // En platos enviados que la cocina aún no empieza.
            $table->unsignedBigInteger('reservado')->default(0)->after('saldo');
        });

        Schema::table('movimientos_insumos', function (Blueprint $table) {
            $table->unsignedBigInteger('pedido_item_id')->nullable()->after('compra_id');
            $table->foreign(['empresa_id', 'local_id', 'pedido_item_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedido_items');
        });

        Schema::table('locales', function (Blueprint $table) {
            // Si falta un insumo de la receta: avisar y vender, o no dejar enviar.
            $table->boolean('bloquear_sin_insumos')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('locales', function (Blueprint $table) {
            $table->dropColumn('bloquear_sin_insumos');
        });

        Schema::table('movimientos_insumos', function (Blueprint $table) {
            $table->dropForeign(['empresa_id', 'local_id', 'pedido_item_id']);
            $table->dropColumn('pedido_item_id');
        });

        Schema::table('existencias_insumos', function (Blueprint $table) {
            $table->dropColumn('reservado');
        });

        Schema::dropIfExists('pedido_item_insumos');
        Schema::dropIfExists('receta_lineas');
        Schema::dropIfExists('recetas');
        Schema::dropIfExists('preparaciones');
    }
};
