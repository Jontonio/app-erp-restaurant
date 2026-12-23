<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('locales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre');
            $table->string('direccion')->nullable();
            $table->unsignedInteger('version_carta')->default(1);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
            // Destino de las claves foráneas compuestas (empresa_id, local_id).
            $table->unique(['empresa_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('locales');
    }
};
