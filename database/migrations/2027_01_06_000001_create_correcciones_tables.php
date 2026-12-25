<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correcciones de boletas y facturas, y el dinero que se devuelve por ellas. El comprobante
 * no cambia: deja de valer porque aquí consta con qué se anuló.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumenes_sunat', function (Blueprint $table) {
            // alta, anulacion o baja (App\Enums\TipoResumen).
            $table->string('tipo', 20)->default('alta')->after('empresa_id');
        });

        Schema::table('ventas', function (Blueprint $table) {
            $table->decimal('devuelto', 10, 2)->default(0);
        });

        Schema::create('correcciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('venta_id');
            $table->unsignedBigInteger('comprobante_id');
            // nota_credito, baja o sin_efecto (App\Enums\TipoCorreccion).
            $table->string('tipo', 20);
            // Catálogo 09 de SUNAT, solo en la nota de crédito.
            $table->char('codigo_motivo', 2)->nullable();
            $table->string('motivo', 200);
            // El comprobante deja de valer entero.
            $table->boolean('anula');
            $table->unsignedBigInteger('nota_id')->nullable()->unique();
            // Comprobante nuevo que ocupa su lugar.
            $table->unsignedBigInteger('reemplazo_id')->nullable()->unique();
            $table->unsignedBigInteger('turno_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('autorizado_por');
            // Solo la baja: su camino en SUNAT. La nota de crédito tiene el suyo en envios_sunat.
            $table->unsignedBigInteger('resumen_id')->nullable();
            $table->string('estado', 20)->nullable();
            $table->string('codigo', 20)->nullable();
            $table->string('mensaje', 500)->nullable();
            $table->dateTime('vence_at')->nullable();
            $table->dateTime('respondido_at')->nullable();
            $table->unsignedBigInteger('comprobante_anulado')->storedAs('if(anula, comprobante_id, null)');
            $table->timestamps();

            // Un comprobante se anula una sola vez, aunque lo intenten dos cajas.
            $table->unique('comprobante_anulado');
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['empresa_id', 'estado']);

            foreach (['venta_id' => 'ventas', 'comprobante_id' => 'comprobantes', 'nota_id' => 'comprobantes', 'reemplazo_id' => 'comprobantes', 'turno_id' => 'turnos_caja'] as $columna => $tabla) {
                $table->foreign(['empresa_id', 'local_id', $columna])->references(['empresa_id', 'local_id', 'id'])->on($tabla);
            }

            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'autorizado_por'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'resumen_id'])->references(['empresa_id', 'id'])->on('resumenes_sunat');
        });

        Schema::create('devoluciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('correccion_id');
            // Turno del que sale el dinero, que puede no ser el que cobró.
            $table->unsignedBigInteger('turno_id');
            $table->string('medio', 20);
            $table->decimal('monto', 10, 2);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['turno_id', 'medio']);
            $table->index(['local_id', 'created_at']);
            $table->foreign(['empresa_id', 'local_id', 'correccion_id'])->references(['empresa_id', 'local_id', 'id'])->on('correcciones');
            $table->foreign(['empresa_id', 'local_id', 'turno_id'])->references(['empresa_id', 'local_id', 'id'])->on('turnos_caja');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devoluciones');
        Schema::dropIfExists('correcciones');

        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn('devuelto');
        });

        Schema::table('resumenes_sunat', function (Blueprint $table) {
            $table->dropColumn('tipo');
        });
    }
};
