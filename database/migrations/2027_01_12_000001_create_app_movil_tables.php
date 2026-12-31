<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que necesita la app Android de pedido y cobro: sesiones por PIN, ventas que esperan
 * su pago y frases del dictado que no entendió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sesiones_app', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('dispositivo_id')->constrained('dispositivos');
            $table->unsignedBigInteger('user_id');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('vence_at')->nullable();
            $table->timestamps();

            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        // Todavía no es una venta ni un pedido: la cocina y la caja la reciben recién al completar el pago.
        Schema::create('ventas_app', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('user_id');
            $table->json('datos');
            $table->decimal('total', 10, 2);
            $table->unsignedBigInteger('venta_id')->nullable();
            $table->uuid('clave_idempotencia');
            $table->timestamps();

            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'local_id', 'venta_id'])->references(['empresa_id', 'local_id', 'id'])->on('ventas');
        });

        Schema::create('pagos_app', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('venta_app_id');
            $table->string('medio', 20);
            $table->decimal('monto', 10, 2);
            $table->decimal('recibido', 10, 2)->nullable();
            $table->string('referencia', 40)->nullable();
            $table->uuid('clave_idempotencia');
            $table->timestamps();

            // Un reintento de la app no registra dos veces el mismo pago.
            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->foreign(['empresa_id', 'local_id', 'venta_app_id'])->references(['empresa_id', 'local_id', 'id'])->on('ventas_app');
        });

        Schema::create('frases_no_entendidas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->string('texto', 120);
            $table->unsignedInteger('veces')->default(1);
            $table->timestamps();

            $table->unique(['local_id', 'texto']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('frases_no_entendidas');
        Schema::dropIfExists('pagos_app');
        Schema::dropIfExists('ventas_app');
        Schema::dropIfExists('sesiones_app');
    }
};
