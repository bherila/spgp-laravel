<?php

namespace App\Providers;

use App\Services\PassRequests\ApiAccess;
use BWH\Auth\Support\RateLimits;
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
    /** `POST /login`: per normalized email + IP, with a per-IP ceiling. */
    public const string LOGIN_LIMITER = 'auth-login';

    /** `POST /register`: per IP (each request can create an account and spend an invite). */
    public const string REGISTER_LIMITER = 'auth-register';

    /** `POST /forgot-password`: per normalized email and per IP (each request can email a link). */
    public const string FORGOT_PASSWORD_LIMITER = 'auth-forgot-password';

    /** `POST /reset-password`: per IP (each request checks a reset token). */
    public const string RESET_PASSWORD_LIMITER = 'auth-reset-password';

    /**
     * Register any application services.
     */
    public function register(): void
    {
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
     * Named limiters for the guest auth form posts in routes/web.php.
     *
     * Each route has its own limiter, so its buckets never share a counter with another
     * route's: Laravel keys a named limiter's buckets by the limiter name. Within one
     * limiter each dimension is a separate bucket, prefixed with its dimension, and a request
     * is refused when any of them is exhausted. Addresses are folded and hashed by the
     * auth package's {@see RateLimits::emailKey()} before they become cache keys.
     *
     * Every attempt counts, whatever its outcome. Brute force against one account is also
     * bounded by the auth package's audit-log lockout in AuthController::login.
     */
    private function configureAuthRateLimiting(): void
    {
        RateLimiter::for(self::LOGIN_LIMITER, fn (Request $request): array => [
            Limit::perMinute(5)
                ->by('email-ip:'.RateLimits::emailKey($request).'|'.$request->ip())
                ->response(self::throttledAuthResponse()),
            Limit::perMinute(20)
                ->by('ip:'.$request->ip())
                ->response(self::throttledAuthResponse()),
        ]);

        RateLimiter::for(self::REGISTER_LIMITER, fn (Request $request): Limit => Limit::perHour(10)
            ->by('ip:'.$request->ip())
            ->response(self::throttledAuthResponse()));

        RateLimiter::for(self::FORGOT_PASSWORD_LIMITER, fn (Request $request): array => [
            Limit::perMinute(3)
                ->by('email:'.RateLimits::emailKey($request))
                ->response(self::throttledAuthResponse()),
            Limit::perHour(10)
                ->by('ip:'.$request->ip())
                ->response(self::throttledAuthResponse()),
        ]);

        RateLimiter::for(self::RESET_PASSWORD_LIMITER, fn (Request $request): Limit => Limit::perHour(10)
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
