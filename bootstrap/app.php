<?php

use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();

        $middleware->append(SecurityHeaders::class);

        // O alojamento põe um proxy local à frente da aplicação. Sem isto,
        // $request->ip() devolve sempre 127.0.0.1 e os limites de login e de
        // expediente por IP passam a valer para todos os utilizadores em conjunto.
        // Só se confia no proxy local e só no cabeçalho X-Forwarded-For.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR,
        );

        $middleware->redirectGuestsTo(
            fn(Request $request) => route('login')
        );

        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'permission' => CheckPermission::class,
            'super_admin' => EnsureSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => $request->is('api/*') ||
                $request->expectsJson(),
        );
    })
    ->create();
