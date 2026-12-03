<?php

use App\Http\Middleware\EnsureAgreementAccepted;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Retire sessions carrying a password hash from before a password change.
        $middleware->authenticateSessions();

        // End a session whose provider identity was disabled, deleted, reset or ungranted.
        // A no-op until BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED (or a recorded cutover); the
        // `logout` route is always let through (bherila-auth.provider_identity.except_routes).
        $middleware->web(append: [RequireActiveProviderSession::class]);

        // The confidentiality agreement, on every signed-in page and session API route.
        $middleware->alias(['agreement' => EnsureAgreementAccepted::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $exception): bool => $request->is('api/v1/*', 'mcp/*')
            || ($request->is('api/*') && $exception instanceof ValidationException)
            || $request->expectsJson()
        );
        Integration::handles($exceptions);
    })->create();

$app->afterBootstrapping(LoadConfiguration::class, function (): void {
    $trustedProxies = config('proxies.trusted');

    if (is_string($trustedProxies) && $trustedProxies !== '') {
        TrustProxies::at(
            $trustedProxies === '*'
                ? '*'
                : array_filter(array_map('trim', explode(',', $trustedProxies))),
        );

        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PREFIX
            | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
    }
});

return $app;
