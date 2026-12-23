<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de solo inserción: los triggers rechazan cualquier cambio o borrado,
 * también los hechos fuera de la aplicación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auditoria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('local_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('accion', 60);
            $table->string('sujeto_tipo', 40);
            $table->unsignedBigInteger('sujeto_id');
            $table->json('antes')->nullable();
            $table->json('despues')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['empresa_id', 'accion', 'created_at']);
            $table->index(['empresa_id', 'sujeto_tipo', 'sujeto_id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        $rechazo = match (DB::getDriverName()) {
            'mysql', 'mariadb' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La auditoria no se puede modificar'",
            'sqlite' => "BEGIN SELECT RAISE(ABORT, 'La auditoria no se puede modificar'); END",
        };

        foreach (['UPDATE', 'DELETE'] as $operacion) {
            $nombre = 'auditoria_sin_'.strtolower($operacion);
            DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$operacion} ON auditoria FOR EACH ROW {$rechazo}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('auditoria');
    }
};
