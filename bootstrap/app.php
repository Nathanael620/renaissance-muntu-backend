<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    
->withMiddleware(function (Middleware $middleware): void {
    $middleware->statefulApi();

    $middleware->preventRequestForgery(
        except: [
            'api/contact',
            'api/partnerships',
        ],
    );
    $middleware->redirectGuestsTo(
        fn (Request $request): ?string => $request->is('api/*')
            ? null
            : route('login'),
    );

    $middleware->alias([
        'admin.permission' => \App\Http\Middleware\EnsureAdminPermission::class,
        'donor.access' => \App\Http\Middleware\EnsureDonorAccess::class,
    ]);
})

    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
