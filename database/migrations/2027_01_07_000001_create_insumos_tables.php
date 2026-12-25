<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Insumos (arroz, papa, aceite), su stock por local y los proveedores. Las cantidades
 * van en enteros: gramos, mililitros o unidades.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 150);
            // Nulo: en el mercado no todos tienen RUC.
            $table->char('ruc', 11)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'ruc']);
            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::create('insumos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 100);
            $table->string('unidad', 20);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::create('existencias_insumos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('insumo_id');
            $table->bigInteger('saldo')->default(0);
            // Al llegar a este saldo se avisa que toca comprar. En 0 no se avisa.
            $table->unsignedBigInteger('minimo')->default(0);
            $table->timestamps();

            $table->unique(['local_id', 'insumo_id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
        });

        Schema::create('movimientos_insumos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('insumo_id');
            $table->string('tipo', 20);
            // Con signo: lo que suma o resta al saldo.
            $table->bigInteger('cantidad');
            // Saldo después de este movimiento, para leer el kardex sin recalcular.
            $table->bigInteger('saldo');
            $table->string('motivo', 200)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['local_id', 'insumo_id', 'id']);
            $table->index(['local_id', 'tipo', 'created_at']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('conteos_insumos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('insumo_id');
            $table->unsignedBigInteger('user_id');
            $table->bigInteger('teorico');
            $table->unsignedBigInteger('contado');
            $table->bigInteger('diferencia');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['local_id', 'insumo_id', 'created_at']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'insumo_id'])->references(['empresa_id', 'id'])->on('insumos');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        $rechazo = match (DB::getDriverName()) {
            'mysql', 'mariadb' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de insumos no se pueden modificar'",
            'sqlite' => "BEGIN SELECT RAISE(ABORT, 'Los movimientos de insumos no se pueden modificar'); END",
        };

        foreach (['UPDATE', 'DELETE'] as $operacion) {
            $nombre = 'movimientos_insumos_sin_'.strtolower($operacion);
            DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$operacion} ON movimientos_insumos FOR EACH ROW {$rechazo}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('conteos_insumos');
        Schema::dropIfExists('movimientos_insumos');
        Schema::dropIfExists('existencias_insumos');
        Schema::dropIfExists('insumos');
        Schema::dropIfExists('proveedores');
    }
};
