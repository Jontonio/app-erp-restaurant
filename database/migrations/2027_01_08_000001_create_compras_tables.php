<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras a proveedores. Suben el stock de insumos y de productos por unidad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compras', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('proveedor_id');
            $table->string('comprobante', 20);
            $table->string('numero', 20)->nullable();
            // Fecha del comprobante; el stock sube cuando se registra.
            $table->date('fecha');
            $table->decimal('total', 12, 2);
            // El que figura en el comprobante; no se calcula con ninguna tasa.
            $table->decimal('igv', 12, 2)->default(0);
            // Solo si se pagó con efectivo de un turno.
            $table->unsignedBigInteger('turno_id')->nullable();
            $table->uuid('clave_idempotencia');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('anulada_at')->nullable();
            $table->unsignedBigInteger('anulada_por')->nullable();
            $table->string('motivo_anulacion', 200)->nullable();
            // Un mismo comprobante no se registra dos veces, salvo que se anule.
            $table->string('numero_vigente', 41)->nullable()->storedAs("if(anulada_at is null and numero is not null, concat(comprobante, ' ', numero), null)");
            $table->timestamps();

            $table->unique(['empresa_id', 'proveedor_id', 'numero_vigente']);
            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['local_id', 'fecha']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'proveedor_id'])->references(['empresa_id', 'id'])->on('proveedores');
            $table->foreign(['empresa_id', 'local_id', 'turno_id'])->references(['empresa_id', 'local_id', 'id'])->on('turnos_caja');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'anulada_por'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('compra_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('compra_id');
            // Uno de los dos: insumo o producto por unidad.
            $table->unsignedBigInteger('insumo_id')->nullable();
            $table->unsignedBigInteger('producto_id')->nullable();
            // 3 sacos de 50 kg: cantidad 3, contenido 50000 gramos, unidades 150000.
            $table->decimal('cantidad', 10, 3);
            $table->unsignedBigInteger('contenido');
            $table->unsignedBigInteger('unidades');
            // Lo que costó la línea, con su IGV incluido.
            $table->decimal('importe', 12, 2);
            $table->decimal('igv', 12, 2)->default(0);

            $table->foreign(['empresa_id', 'local_id', 'compra_id'])->references(['empresa_id', 'local_id', 'id'])->on('compras');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
        });

        foreach (['movimientos_stock', 'movimientos_insumos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->unsignedBigInteger('compra_id')->nullable()->after('user_id');
                $table->foreign(['empresa_id', 'local_id', 'compra_id'])->references(['empresa_id', 'local_id', 'id'])->on('compras');
            });
        }
    }

    public function down(): void
    {
        foreach (['movimientos_stock', 'movimientos_insumos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropForeign(['empresa_id', 'local_id', 'compra_id']);
                $table->dropColumn('compra_id');
            });
        }

        Schema::dropIfExists('compra_items');
        Schema::dropIfExists('compras');
    }
};
