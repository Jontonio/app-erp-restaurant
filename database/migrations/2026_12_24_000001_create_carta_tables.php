<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada tabla se relaciona por (empresa_id, id) para que la base de datos impida
 * cruces entre empresas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('local_id');
            $table->string('nombre', 40);
            $table->string('tipo', 20);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'local_id', 'nombre']);
            // Destino de la clave que ata la estación de un producto a su mismo local.
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
        });

        Schema::create('categorias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 60);
            $table->unsignedInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::create('productos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('categoria_id');
            $table->string('tipo', 20)->default('simple');
            $table->string('nombre', 100);
            $table->string('nombre_corto', 30)->nullable();
            $table->string('descripcion', 500)->nullable();
            $table->string('foto')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'categoria_id'])->references(['empresa_id', 'id'])->on('categorias');
        });

        Schema::create('producto_sinonimos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('producto_id');
            $table->string('texto', 60);

            $table->unique(['producto_id', 'texto']);
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos')->cascadeOnDelete();
        });

        Schema::create('variantes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('producto_id');
            $table->string('nombre', 40);
            $table->unsignedInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos');
        });

        Schema::create('grupos_opciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('producto_id');
            $table->string('nombre', 60);
            $table->unsignedTinyInteger('minimo')->default(0);
            $table->unsignedTinyInteger('maximo')->default(1);
            $table->unsignedInteger('orden')->default(0);
            $table->timestamps();

            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos')->cascadeOnDelete();
        });

        Schema::create('opciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('grupo_id');
            $table->string('nombre', 60);
            $table->decimal('costo_extra', 10, 2)->default(0);
            $table->unsignedInteger('orden')->default(0);
            $table->timestamps();

            $table->foreign(['empresa_id', 'grupo_id'])->references(['empresa_id', 'id'])->on('grupos_opciones')->cascadeOnDelete();
        });

        Schema::create('combo_componentes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('combo_id');
            $table->unsignedBigInteger('variante_id');
            $table->unsignedSmallInteger('cantidad')->default(1);

            $table->unique(['combo_id', 'variante_id']);
            $table->foreign(['empresa_id', 'combo_id'])->references(['empresa_id', 'id'])->on('productos')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'variante_id'])->references(['empresa_id', 'id'])->on('variantes');
        });

        Schema::create('producto_local', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('producto_id');
            $table->unsignedBigInteger('estacion_id')->nullable();
            $table->boolean('disponible')->default(true);
            $table->boolean('agotado')->default(false);
            $table->timestamps();

            $table->unique(['local_id', 'producto_id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'producto_id'])->references(['empresa_id', 'id'])->on('productos')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'local_id', 'estacion_id'])->references(['empresa_id', 'local_id', 'id'])->on('estaciones');
        });

        Schema::create('precios', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('variante_id');
            $table->string('canal', 20);
            $table->decimal('precio', 10, 2);
            $table->timestamps();

            $table->unique(['local_id', 'variante_id', 'canal']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'variante_id'])->references(['empresa_id', 'id'])->on('variantes');
        });
    }

    public function down(): void
    {
        foreach ([
            'precios', 'producto_local', 'combo_componentes', 'opciones', 'grupos_opciones',
            'variantes', 'producto_sinonimos', 'productos', 'categorias', 'estaciones',
        ] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
