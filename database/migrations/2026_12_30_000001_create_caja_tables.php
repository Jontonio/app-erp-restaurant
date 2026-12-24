<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cajas y turnos. Las columnas calculadas impiden en la base de datos dos turnos
 * abiertos en la misma caja o del mismo cajero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cajas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->string('nombre', 40);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'local_id', 'nombre']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
        });

        Schema::create('turnos_caja', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('caja_id');
            $table->unsignedBigInteger('user_id');
            $table->decimal('monto_inicial', 10, 2);
            $table->timestamp('abierto_at');
            $table->timestamp('cerrado_at')->nullable();
            $table->unsignedBigInteger('cerrado_por')->nullable();
            $table->decimal('efectivo_esperado', 10, 2)->nullable();
            $table->decimal('efectivo_contado', 10, 2)->nullable();
            $table->decimal('diferencia', 10, 2)->nullable();
            // Cantidad por denominación al cerrar, para revisar el arqueo después.
            $table->json('arqueo')->nullable();
            $table->string('observacion', 200)->nullable();
            $table->unsignedBigInteger('caja_abierta')->storedAs('if(cerrado_at is null, caja_id, null)');
            $table->unsignedBigInteger('cajero_con_turno')->storedAs('if(cerrado_at is null, user_id, null)');
            $table->timestamps();

            $table->unique('caja_abierta');
            $table->unique('cajero_con_turno');
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['local_id', 'abierto_at']);
            $table->foreign(['empresa_id', 'local_id', 'caja_id'])->references(['empresa_id', 'local_id', 'id'])->on('cajas');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'cerrado_por'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('movimientos_caja', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('turno_id');
            // gasto, retiro o ingreso (App\Enums\TipoMovimientoCaja).
            $table->string('tipo', 20);
            $table->decimal('monto', 10, 2);
            $table->string('motivo', 200);
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign(['empresa_id', 'local_id', 'turno_id'])->references(['empresa_id', 'local_id', 'id'])->on('turnos_caja');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        $rechazo = match (DB::getDriverName()) {
            'mysql', 'mariadb' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de caja no se pueden modificar'",
            'sqlite' => "BEGIN SELECT RAISE(ABORT, 'Los movimientos de caja no se pueden modificar'); END",
        };

        foreach (['UPDATE', 'DELETE'] as $operacion) {
            $nombre = 'movimientos_caja_sin_'.strtolower($operacion);
            DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$operacion} ON movimientos_caja FOR EACH ROW {$rechazo}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_caja');
        Schema::dropIfExists('turnos_caja');
        Schema::dropIfExists('cajas');
    }
};
