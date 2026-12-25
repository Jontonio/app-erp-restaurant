<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Costo promedio por local de cada insumo y producto, el costo de cada movimiento y el
 * costo de lo vendido. Los costos van por unidad menor (gramo, mililitro, unidad u
 * octavo), sin IGV; el costo con IGV se guarda aparte. Nulo es "sin costo", no cero.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['existencias_insumos', 'existencias'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->decimal('costo', 18, 8)->nullable();
                $table->decimal('costo_igv', 18, 8)->nullable();
            });
        }

        foreach (['movimientos_insumos', 'movimientos_stock'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                // Costo por unidad menor con que entró o salió, sin IGV.
                $table->decimal('costo', 18, 8)->nullable();
            });
        }

        Schema::table('venta_items', function (Blueprint $table) {
            // Lo que costó la línea al cobrarla, con el promedio del local en ese momento.
            $table->decimal('costo', 12, 4)->nullable();
            $table->decimal('costo_igv', 12, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venta_items', function (Blueprint $table) {
            $table->dropColumn(['costo', 'costo_igv']);
        });

        foreach (['movimientos_insumos', 'movimientos_stock'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropColumn('costo');
            });
        }

        foreach (['existencias_insumos', 'existencias'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropColumn(['costo', 'costo_igv']);
            });
        }
    }
};
