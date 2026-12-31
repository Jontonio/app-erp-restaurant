<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * En MariaDB/MySQL con explicit_defaults_for_timestamp apagado (lo normal en XAMPP), la
 * primera columna TIMESTAMP NOT NULL sin valor por defecto recibe "ON UPDATE CURRENT_TIMESTAMP":
 * cerrar el turno pisaba la hora de apertura. Con un valor por defecto explícito ya no lo recibe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('turnos_caja', function (Blueprint $table) {
            $table->timestamp('abierto_at')->useCurrent()->change();
        });
    }

    public function down(): void
    {
        Schema::table('turnos_caja', function (Blueprint $table) {
            $table->timestamp('abierto_at')->change();
        });
    }
};
