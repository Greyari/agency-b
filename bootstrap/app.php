<?php

use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\TouchSession;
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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'can_do' => EnsurePermission::class,
            'password.changed' => EnsurePasswordChanged::class,
            'session.touch' => TouchSession::class,
        ]);

        // Behind App Service and the Static Web Apps linked backend every request arrives from
        // the proxy. Without this the login throttle keys every user on the proxy's address and
        // X-Forwarded-Proto is ignored.
        //
        // Driven by the environment, never hardcoded: '*' is only safe where the app cannot be
        // reached except through the proxy. On Azure the linked backend enforces exactly that
        // (a direct request answers 400); on a directly reachable host, trusting every hop
        // would let a caller choose their own X-Forwarded-For. Default: trust nothing.
        //
        // env() and not config(): this runs while the kernel is resolved, before the config
        // repository exists. The value is a real process environment variable in every
        // container, so env() still reads it when config is cached.
        $proxies = env('TRUSTED_PROXIES');

        if (filled($proxies)) {
            $middleware->trustProxies(
                at: $proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies)),
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO,
            );
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
