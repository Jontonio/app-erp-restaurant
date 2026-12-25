<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ticketeras y cola de impresión. El ticket se guarda ya armado: reimprimirlo da
 * siempre el mismo papel, aunque después cambie la cuenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locales', function (Blueprint $table) {
            // Clave del programa de impresión de la PC del local; solo se guarda su hash.
            $table->char('impresion_token_hash', 64)->nullable()->unique();
            $table->timestamp('impresion_vista_at')->nullable();
        });

        Schema::create('impresoras', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->string('nombre', 40);
            // red o windows (App\Enums\ConexionImpresora).
            $table->string('conexion', 20);
            // "192.168.1.50:9100" o el nombre de la impresora en Windows.
            $table->string('destino', 120);
            // Letras por línea: 48 en papel de 80 mm, 32 en 58 mm.
            $table->unsignedTinyInteger('columnas')->default(48);
            $table->boolean('precuentas')->default(false);
            $table->boolean('notas_venta')->default(false);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'local_id', 'nombre']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
        });

        Schema::table('estaciones', function (Blueprint $table) {
            // Donde sale su comanda de respaldo; nulo si solo usa la pantalla.
            $table->unsignedBigInteger('impresora_id')->nullable();
            $table->foreign(['empresa_id', 'local_id', 'impresora_id'])->references(['empresa_id', 'local_id', 'id'])->on('impresoras');
        });

        Schema::create('trabajos_impresion', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('impresora_id');
            // comanda, anulacion, precuenta, nota_venta o prueba (App\Enums\TipoTicket).
            $table->string('tipo', 20);
            $table->string('titulo', 120);
            // Órdenes para la ticketera (ESC/POS).
            $table->binary('contenido');
            // Evita poner dos veces en la cola el mismo ticket; nulo si repetirlo es a propósito.
            $table->string('clave', 80)->nullable();
            $table->string('estado', 20)->default('pendiente');
            // Instalación del programa que recibió el ticket: solo ella sabe si ya salió.
            $table->uuid('equipo')->nullable();
            $table->timestamp('enviado_at')->nullable();
            $table->timestamp('impreso_at')->nullable();
            $table->string('error', 200)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'clave']);
            $table->index(['local_id', 'estado', 'id']);
            $table->foreign(['empresa_id', 'local_id', 'impresora_id'])->references(['empresa_id', 'local_id', 'id'])->on('impresoras');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trabajos_impresion');

        Schema::table('estaciones', function (Blueprint $table) {
            $table->dropForeign(['empresa_id', 'local_id', 'impresora_id']);
            $table->dropColumn('impresora_id');
        });

        Schema::dropIfExists('impresoras');

        Schema::table('locales', function (Blueprint $table) {
            $table->dropColumn(['impresion_token_hash', 'impresion_vista_at']);
        });
    }
};
