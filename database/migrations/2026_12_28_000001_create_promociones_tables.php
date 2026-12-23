<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promociones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('local_id');
            $table->string('nombre', 60);
            $table->string('tipo', 20);
            $table->decimal('valor', 10, 2);
            // Días de la semana (1 = lunes) y canales en los que vale.
            $table->json('dias');
            $table->json('canales');
            // Sin horas, vale todo el día. Si termina antes de empezar, sigue hasta el día siguiente.
            $table->time('hora_inicio')->nullable();
            $table->time('hora_fin')->nullable();
            $table->date('desde')->nullable();
            $table->date('hasta')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'local_id', 'nombre']);
            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
        });

        Schema::create('promocion_variante', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('promocion_id');
            $table->unsignedBigInteger('variante_id');

            $table->unique(['promocion_id', 'variante_id']);
            $table->foreign(['empresa_id', 'promocion_id'])->references(['empresa_id', 'id'])->on('promociones')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'variante_id'])->references(['empresa_id', 'id'])->on('variantes');
        });

        Schema::table('pedido_items', function (Blueprint $table) {
            // Copia de la promoción aplicada: no cambia aunque después se edite.
            $table->string('promocion', 60)->nullable();
            $table->decimal('precio_normal', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pedido_items', function (Blueprint $table) {
            $table->dropColumn(['promocion', 'precio_normal']);
        });

        Schema::dropIfExists('promocion_variante');
        Schema::dropIfExists('promociones');
    }
};
