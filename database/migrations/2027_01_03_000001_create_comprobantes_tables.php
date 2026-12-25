<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobantes electrónicos, separados de la venta. Se guardan ya firmados y la base
 * rechaza cambiarlos: lo que responda SUNAT se registra aparte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comprobantes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('venta_id');
            $table->unsignedBigInteger('serie_id');
            $table->unsignedBigInteger('user_id');
            $table->string('tipo_documento', 20);
            $table->char('serie', 4);
            $table->unsignedInteger('numero');
            $table->dateTime('emitido_at');
            // Catálogo 06 de SUNAT (App\Enums\DocumentoIdentidad).
            $table->char('cliente_tipo', 1);
            $table->string('cliente_numero', 15)->default('');
            $table->string('cliente_nombre', 200);
            $table->string('cliente_direccion', 200)->nullable();
            // Copia de las tasas del día de la emisión.
            $table->string('regimen', 30);
            $table->decimal('igv', 5, 2);
            $table->decimal('ipm', 5, 2);
            $table->decimal('gravado', 10, 2);
            $table->decimal('impuesto', 10, 2);
            $table->decimal('descuento', 10, 2);
            $table->decimal('total', 10, 2);
            $table->mediumText('xml');
            $table->string('hash', 100);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['serie_id', 'numero']);
            $table->unique(['empresa_id', 'tipo_documento', 'serie', 'numero']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['local_id', 'emitido_at']);
            $table->foreign(['empresa_id', 'local_id', 'venta_id'])->references(['empresa_id', 'local_id', 'id'])->on('ventas');
            $table->foreign(['empresa_id', 'local_id', 'serie_id'])->references(['empresa_id', 'local_id', 'id'])->on('series');
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users');
        });

        Schema::create('comprobante_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('comprobante_id');
            $table->foreignId('venta_item_id')->constrained('venta_items');
            $table->string('descripcion', 200);
            $table->unsignedSmallInteger('cantidad');
            // Con impuesto y antes del descuento.
            $table->decimal('importe', 10, 2);
            // Sin impuesto: valor antes del descuento, descuento y base que queda.
            $table->decimal('valor', 10, 2);
            $table->decimal('descuento', 10, 2);
            $table->decimal('base', 10, 2);
            $table->decimal('impuesto', 10, 2);

            $table->foreign(['empresa_id', 'local_id', 'comprobante_id'])->references(['empresa_id', 'local_id', 'id'])->on('comprobantes');
        });

        foreach (['comprobantes', 'comprobante_items'] as $tabla) {
            $rechazo = match (DB::getDriverName()) {
                'mysql', 'mariadb' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Un comprobante emitido no se puede modificar'",
                'sqlite' => "BEGIN SELECT RAISE(ABORT, 'Un comprobante emitido no se puede modificar'); END",
            };

            foreach (['UPDATE', 'DELETE'] as $operacion) {
                $nombre = "{$tabla}_sin_".strtolower($operacion);
                DB::unprepared("CREATE TRIGGER {$nombre} BEFORE {$operacion} ON {$tabla} FOR EACH ROW {$rechazo}");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('comprobante_items');
        Schema::dropIfExists('comprobantes');
    }
};
