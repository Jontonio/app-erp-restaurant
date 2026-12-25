<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // Firmado fuera de producción: no vale ante SUNAT, aunque se reimprima después.
            $table->boolean('prueba')->default(true)->after('hash');
            // Para recordar los datos de un cliente por su documento.
            $table->index(['empresa_id', 'cliente_numero']);
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'cliente_numero']);
            $table->dropColumn('prueba');
        });
    }
};
