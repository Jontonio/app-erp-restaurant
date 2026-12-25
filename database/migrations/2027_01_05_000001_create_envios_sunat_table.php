<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que pasa con cada comprobante en SUNAT. Va aparte porque el comprobante firmado no cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resumenes_sunat', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            // Día de las boletas que informa, y día y número que identifican al resumen.
            $table->date('emision');
            $table->date('generado');
            $table->unsignedSmallInteger('correlativo');
            $table->boolean('prueba');
            $table->mediumText('xml');
            $table->string('ticket', 60)->nullable();
            $table->string('estado', 20);
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->string('codigo', 20)->nullable();
            $table->string('mensaje', 500)->nullable();
            $table->mediumText('cdr')->nullable();
            $table->dateTime('proximo_at')->nullable();
            $table->dateTime('respondido_at')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'generado', 'correlativo']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['estado', 'proximo_at']);
        });

        Schema::create('envios_sunat', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('comprobante_id')->unique();
            $table->unsignedBigInteger('resumen_id')->nullable();
            $table->boolean('prueba');
            $table->string('estado', 20);
            $table->unsignedSmallInteger('intentos')->default(0);
            // Se mandó y no se sabe si llegó: se consulta antes de volver a mandar.
            $table->boolean('sin_respuesta')->default(false);
            $table->string('codigo', 20)->nullable();
            $table->string('mensaje', 500)->nullable();
            $table->json('observaciones')->nullable();
            // Constancia de recepción: el ZIP de SUNAT en base64.
            $table->mediumText('cdr')->nullable();
            $table->dateTime('proximo_at')->nullable();
            $table->dateTime('vence_at');
            $table->dateTime('respondido_at')->nullable();
            $table->timestamps();

            $table->index(['estado', 'proximo_at']);
            $table->index(['local_id', 'estado', 'vence_at']);
            $table->foreign(['empresa_id', 'local_id', 'comprobante_id'])->references(['empresa_id', 'local_id', 'id'])->on('comprobantes');
            $table->foreign(['empresa_id', 'resumen_id'])->references(['empresa_id', 'id'])->on('resumenes_sunat');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envios_sunat');
        Schema::dropIfExists('resumenes_sunat');
    }
};
