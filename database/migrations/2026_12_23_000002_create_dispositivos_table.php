<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispositivos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('local_id');
            $table->string('nombre', 60);
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('vinculado_por');
            $table->timestamp('ultimo_acceso_at')->nullable();
            $table->timestamp('revocado_at')->nullable();
            $table->timestamps();

            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'vinculado_por'])->references(['empresa_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispositivos');
    }
};
