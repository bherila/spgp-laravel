<?php

namespace App\Providers;

use App\Services\Auth\DelegatedApplicationAccess;
use App\Services\PassRequests\ApiAccess;
use BWH\Auth\OAuth\DelegatedAccess\ApplicationAccessAdapter;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    /** `POST /register`: per IP (each request can create an account and spend an invite). */
    public const string REGISTER_LIMITER = 'auth-register';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // People's administrator role is managed from the identity provider's directory.
        $this->app->bind(ApplicationAccessAdapter::class, DelegatedApplicationAccess::class);
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::viaRequest(ApiAccess::GUARD, fn () => null);
        config(['auth.guards.'.ApiAccess::GUARD => ['driver' => ApiAccess::GUARD]]);
        RateLimiter::for('pass-request-api', fn (Request $request) => Limit::perMinute(60)->by('pass-request-api:'.$request->ip())
        );
        $this->configureAuthRateLimiting();

        // Propagate the per-request CSP nonce to all Vite-generated script/style tags
        if (! $this->app->runningInConsole() && config('csp.nonce_enabled', true)) {
            Vite::useCspNonce(app('csp-nonce'));
        }

        // Admin gate - check if user has is_admin flag
        Gate::define('admin', function ($user) {
            return $user->isAdmin();
        });

        $this->app['mail.manager']->extend('brevo', function ($config) {
            $configuration = $this->app->make('config');

            return (new BrevoTransportFactory)->create(
                Dsn::fromString($configuration->get('services.brevo.dsn'))
            );
        });
    }

    /**
     * The named limiter for registration (`POST /register`), the one guest form post left here:
     * sign-in and recovery belong to the identity provider at /auth, which throttles its own.
     * Every attempt counts, whatever its outcome.
     */
    private function configureAuthRateLimiting(): void
    {
        RateLimiter::for(self::REGISTER_LIMITER, fn (Request $request): Limit => Limit::perHour(10)
            ->by('ip:'.$request->ip())
            ->response(self::throttledAuthResponse()));
    }

    /**
     * The response for a throttled auth form post: the form's usual redirect back with an
     * `email` error (which every auth page renders) and the non-secret input, or a 429 JSON
     * body for a client that asked for JSON. The rate-limit headers ride along on both.
     *
     * @return Closure(Request, array<string, int|string>): Response
     */
    private static function throttledAuthResponse(): Closure
    {
        return static function (Request $request, array $headers): Response {
            $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
            $message = 'Too many attempts. Please try again in '.self::waitPhrase($retryAfter).'.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'errors' => ['email' => [$message]],
                ], Response::HTTP_TOO_MANY_REQUESTS, $headers);
            }

            return back()
                ->withErrors(['email' => $message])
                ->withInput($request->except(['password', 'password_confirmation', 'current_password', 'token']))
                ->withHeaders($headers);
        };
    }

    private static function waitPhrase(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds === 1 ? '1 second' : $seconds.' seconds';
        }

        $minutes = (int) ceil($seconds / 60);

        return $minutes === 1 ? '1 minute' : $minutes.' minutes';
    }
}
