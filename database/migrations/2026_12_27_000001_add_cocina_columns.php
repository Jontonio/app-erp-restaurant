<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estaciones', function (Blueprint $table) {
            // Desde cuántos minutos de espera se resalta una comanda.
            $table->unsignedTinyInteger('minutos_demora')->default(15);
        });

        Schema::table('pedido_items', function (Blueprint $table) {
            // Cuándo confirmó el mozo que recogió el plato listo.
            $table->timestamp('recogido_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pedido_items', function (Blueprint $table) {
            $table->dropColumn('recogido_at');
        });

        Schema::table('estaciones', function (Blueprint $table) {
            $table->dropColumn('minutos_demora');
        });
    }
};
