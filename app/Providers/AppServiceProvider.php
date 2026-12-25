<?php

namespace App\Providers;

use App\Enums\CanalVenta;
use App\Enums\Permiso;
use App\Http\Middleware\DispositivoVinculado;
use App\Http\Middleware\EstablecerEmpresa;
use App\Models\Scopes\EmpresaScope;
use App\Models\User;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\FacturadorElectronico;
use App\Services\Facturacion\FacturadorGreenter;
use App\Services\Facturacion\SunatSoap;
use App\Support\EmpresaActual;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(EmpresaActual::class);
        $this->app->bind(FacturadorElectronico::class, FacturadorGreenter::class);
        $this->app->bind(CanalSunat::class, SunatSoap::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Al autenticar todavía no hay empresa activa: es el usuario quien la determina.
        Auth::provider('usuarios_empresa', function (Application $app, array $config): EloquentUserProvider {
            return (new EloquentUserProvider($app['hash'], $config['model']))
                ->withQuery(fn ($query) => $query->withoutGlobalScope(EmpresaScope::class));
        });

        // Los datos comunes de la carta afectan a todos los locales: un administrador solo
        // los cambia si los tiene todos a cargo. Precios y disponibilidad son por local.
        Gate::define('editar-carta-comun', fn (User $user): bool => $user->can(Permiso::GestionarCarta->value)
            && $user->accedeATodosLosLocales());

        // Quien atiende mesas toma cualquier pedido; el cajero, solo los que no llevan mesa.
        Gate::define('tomar-pedido', fn (User $user, CanalVenta $canal): bool => $user->can(Permiso::AtenderMesas->value)
            || ($canal !== CanalVenta::Salon && $user->can(Permiso::TomarSinMesa->value)));

        // composer run dev también levanta el programador, que reintenta los envíos a SUNAT.
        DevCommands::artisan('schedule:work', 'programador');

        Livewire::addPersistentMiddleware([EstablecerEmpresa::class, DispositivoVinculado::class]);
    }
}
