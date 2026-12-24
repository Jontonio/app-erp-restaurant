<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre del día de un local. Guarda el resumen tal como se vio al cerrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cierres_dia', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->date('fecha');
            $table->unsignedBigInteger('user_id');
            $table->json('resumen');
            $table->string('observacion', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['local_id', 'fecha']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cierres_dia');
    }
};
