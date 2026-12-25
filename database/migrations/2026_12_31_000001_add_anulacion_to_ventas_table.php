<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación de una nota de venta. La venta no se borra ni libera su número: solo
 * pasa a estado "anulada" con quién lo pidió, quién lo autorizó y el motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->timestamp('anulada_at')->nullable();
            $table->unsignedBigInteger('anulada_por')->nullable();
            $table->unsignedBigInteger('anulacion_autorizada_por')->nullable();
            $table->string('anulacion_motivo', 200)->nullable();

            $table->foreign(['empresa_id', 'anulada_por'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'anulacion_autorizada_por'])->references(['empresa_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropForeign(['empresa_id', 'anulada_por']);
            $table->dropForeign(['empresa_id', 'anulacion_autorizada_por']);
            $table->dropColumn(['anulada_at', 'anulada_por', 'anulacion_autorizada_por', 'anulacion_motivo']);
        });
    }
};
