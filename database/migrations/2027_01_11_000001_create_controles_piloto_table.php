<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que un administrador vio en el salón cada día del piloto: el servidor no puede saber
 * de un pedido que nunca le llegó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('controles_piloto', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->date('fecha');
            $table->boolean('sin_perdidas');
            $table->string('observacion', 500)->nullable();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();

            $table->unique(['local_id', 'fecha']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('controles_piloto');
    }
};
