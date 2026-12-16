<?php

use App\Http\Middleware\CtiAppKey;
use App\Http\Middleware\CtiAuth;
use App\Http\Middleware\CtiInputGuard;
use App\Http\Middleware\CtiPermission;
use App\Http\Middleware\CtiRateLimit;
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
            'cti.appkey' => CtiAppKey::class,
            'cti.auth' => CtiAuth::class,
            'cti.perm' => CtiPermission::class,
            'cti.input' => CtiInputGuard::class,
            'cti.ratelimit' => CtiRateLimit::class,
        ]);

        // Xác thực token CTI + kiểm tra định dạng input cho route CTI
        $middleware->group('cti', [
            'cti.auth',
            'cti.input',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
