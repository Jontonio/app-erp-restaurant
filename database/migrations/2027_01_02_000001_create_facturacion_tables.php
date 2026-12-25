<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos para emitir comprobantes. Las tasas son de ley y comunes a la plataforma; cada
 * empresa guarda qué régimen le corresponde y desde cuándo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasas_impuesto', function (Blueprint $table) {
            $table->id();
            $table->string('regimen', 30);
            $table->decimal('igv', 5, 2);
            $table->decimal('ipm', 5, 2);
            $table->date('desde');
            $table->date('hasta')->nullable();
            $table->timestamps();

            $table->unique(['regimen', 'desde']);
        });

        // Ley 32219 y tabla de SUNAT. La tasa especial termina en 2027: para 2028 debe cargarse la que rija.
        DB::table('tasas_impuesto')->insert(array_map(
            fn (array $tasa): array => [...array_combine(['regimen', 'igv', 'ipm', 'desde', 'hasta'], $tasa), 'created_at' => now(), 'updated_at' => now()],
            [
                ['restaurante_mype', '8.00', '2.50', '2026-01-01', '2026-12-31'],
                ['restaurante_mype', '12.00', '3.00', '2027-01-01', '2027-12-31'],
                ['general', '15.50', '2.50', '2026-01-01', '2026-12-31'],
                ['general', '15.00', '3.00', '2027-01-01', null],
            ],
        ));

        Schema::create('regimenes_empresa', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('regimen', 30);
            $table->date('desde');
            $table->timestamps();

            $table->unique(['empresa_id', 'desde']);
        });

        Schema::create('datos_fiscales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas');
            $table->string('direccion', 200)->nullable();
            $table->char('ubigeo', 6)->nullable();
            $table->string('departamento', 60)->nullable();
            $table->string('provincia', 60)->nullable();
            $table->string('distrito', 60)->nullable();
            // Cifrados con la clave de la aplicación.
            $table->text('sol_usuario')->nullable();
            $table->text('sol_clave')->nullable();
            $table->mediumText('certificado')->nullable();
            $table->string('certificado_titular')->nullable();
            $table->boolean('certificado_con_ruc')->default(false);
            $table->dateTime('certificado_vence_at')->nullable();
            $table->timestamps();
        });

        Schema::table('locales', function (Blueprint $table) {
            // Código de establecimiento anexo en SUNAT; 0000 es el domicilio fiscal.
            $table->char('codigo_sunat', 4)->default('0000');
        });

        Schema::table('series', function (Blueprint $table) {
            // Último número usado en el sistema anterior. Mientras coincida con ultimo_numero, la serie no se usó aquí.
            $table->unsignedInteger('numero_inicial')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('series', fn (Blueprint $table) => $table->dropColumn('numero_inicial'));
        Schema::table('locales', fn (Blueprint $table) => $table->dropColumn('codigo_sunat'));
        Schema::dropIfExists('datos_fiscales');
        Schema::dropIfExists('regimenes_empresa');
        Schema::dropIfExists('tasas_impuesto');
    }
};
