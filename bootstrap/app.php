<?php

use App\Http\Middleware\EnsureMasterInstallation;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SetApplicationLocale;
use App\Services\UserFacingMessage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(EnsureMasterInstallation::class);
        $middleware->web(append: [SetApplicationLocale::class]);
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'user.active' => EnsureUserIsActive::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $request): string => route('login'));
        $middleware->redirectUsersTo(fn (Request $request): string => route(config('kokshoping.installation') === 'master' ? 'master.dashboard' : 'admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (DomainException $exception, Request $request) {
            if (app()->environment('local') && config('app.debug')) {
                return null;
            }

            $message = UserFacingMessage::fromException($exception);

            return $request->expectsJson() ? response()->json(['message' => $message], 422) : response($message, 422);
        });
        $exceptions->render(function (QueryException $exception, Request $request) {
            if (app()->environment('local') && config('app.debug')) {
                return null;
            }

            $message = trans('interface.errors.operation_failed', [], 'ar');

            return $request->expectsJson() ? response()->json(['message' => $message], 500) : response($message, 500);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
