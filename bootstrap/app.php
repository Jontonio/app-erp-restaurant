<?php

use App\Exceptions\ErrorDeApp;
use App\Http\Middleware\DispositivoVinculado;
use App\Http\Middleware\EstablecerEmpresa;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\Menu;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', 'auth', 'empresa']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'empresa' => EstablecerEmpresa::class,
            'dispositivo' => DispositivoVinculado::class,
        ]);

        // Cambiar la contraseña cierra las demás sesiones del usuario.
        $middleware->authenticateSessions();

        $middleware->redirectTo(
            guests: fn (Request $request): string => match (true) {
                $request->is('plataforma', 'plataforma/*') => route('plataforma.login'),
                ! Menu::soloApp() && $request->hasCookie(VinculoDispositivo::COOKIE) => route('acceso.pin'),
                default => route('login'),
            },
            users: fn (Request $request): string => route(
                $request->is('plataforma/*') ? 'plataforma.empresas' : 'inicio',
            ),
        );

        // La empresa debe estar activa antes de buscar los modelos de la URL.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EstablecerEmpresa::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // La app móvil espera siempre un código y un mensaje.
        $exceptions->dontReport(ErrorDeApp::class);
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/v1/*') ? ErrorDeApp::desde($e)->render() : null);
    })->create();
