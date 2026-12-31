<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo se ve y qué pregunta la app móvil de cada empresa. Sin fila, valen los valores del modelo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuraciones_app', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas');
            $table->string('nombre', 40)->nullable();
            $table->string('lema', 60)->nullable();
            $table->char('color_marca', 7);
            $table->char('color_acento', 7);
            $table->string('logo')->nullable();
            $table->string('portada')->nullable();
            $table->string('qr_yape')->nullable();
            $table->string('qr_plin')->nullable();
            $table->json('atenciones');
            $table->json('medios_pago');
            $table->boolean('nota_venta');
            $table->boolean('dictado');
            $table->boolean('pedir_nombre');
            $table->boolean('sugerir_bebidas');
            $table->string('mensaje_ticket', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuraciones_app');
    }
};
