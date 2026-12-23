<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las claves (empresa_id, local_id, id) impiden que un pedido ocupe la mesa de otro
 * local o de otra empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locales', function (Blueprint $table) {
            // Correlativo interno de pedidos del local.
            $table->unsignedBigInteger('ultimo_pedido')->default(0);
        });

        Schema::create('salones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('local_id');
            $table->string('nombre', 40);
            $table->unsignedInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'local_id', 'nombre']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
        });

        Schema::create('mesas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('salon_id');
            $table->string('nombre', 10);
            $table->unsignedTinyInteger('capacidad')->default(4);
            $table->unsignedTinyInteger('columna');
            $table->unsignedTinyInteger('fila');
            $table->boolean('activo')->default(true);
            $table->unsignedBigInteger('pedido_actual_id')->nullable();
            $table->timestamps();

            $table->unique(['local_id', 'nombre']);
            $table->unique(['salon_id', 'columna', 'fila']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->foreign(['empresa_id', 'local_id', 'salon_id'])->references(['empresa_id', 'local_id', 'id'])->on('salones');
        });

        Schema::create('pedidos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('numero');
            $table->string('canal', 20);
            $table->string('estado', 30);
            $table->unsignedBigInteger('mesa_id')->nullable();
            $table->unsignedBigInteger('mozo_id');
            $table->unsignedBigInteger('unido_a_id')->nullable();
            $table->decimal('total', 10, 2)->default(0);
            $table->timestamp('cuenta_pedida_at')->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->timestamps();

            $table->unique(['local_id', 'numero']);
            $table->unique(['empresa_id', 'local_id', 'id']);
            $table->index(['local_id', 'estado']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales');
            $table->foreign(['empresa_id', 'mozo_id'])->references(['empresa_id', 'id'])->on('users');
            $table->foreign(['empresa_id', 'local_id', 'mesa_id'])->references(['empresa_id', 'local_id', 'id'])->on('mesas');
            $table->foreign(['empresa_id', 'local_id', 'unido_a_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedidos');
        });

        Schema::table('mesas', function (Blueprint $table) {
            $table->foreign(['empresa_id', 'local_id', 'pedido_actual_id'])->references(['empresa_id', 'local_id', 'id'])->on('pedidos');
        });
    }

    public function down(): void
    {
        Schema::table('mesas', function (Blueprint $table) {
            $table->dropForeign(['empresa_id', 'local_id', 'pedido_actual_id']);
        });

        Schema::dropIfExists('pedidos');
        Schema::dropIfExists('mesas');
        Schema::dropIfExists('salones');

        Schema::table('locales', function (Blueprint $table) {
            $table->dropColumn('ultimo_pedido');
        });
    }
};
