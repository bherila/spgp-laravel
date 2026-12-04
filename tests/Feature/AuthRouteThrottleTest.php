<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Any guest form post in routes/web.php is throttled in its own named limiter. Today there is
 * none: sign-in, recovery and registration belong to the identity provider at /auth.
 */
class AuthRouteThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_guest_form_post_has_its_own_named_limiter(): void
    {
        $limiters = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (! in_array('POST', $route->methods(), true) || ! in_array('guest', $middleware, true)) {
                continue;
            }

            $throttles = array_values(array_filter(
                $middleware,
                fn (mixed $entry): bool => is_string($entry) && str_starts_with($entry, 'throttle:'),
            ));

            $this->assertCount(1, $throttles, "POST /{$route->uri()} needs exactly one throttle.");

            $name = substr($throttles[0], strlen('throttle:'));
            $this->assertNotNull(RateLimiter::limiter($name), "POST /{$route->uri()} must use a named limiter, not a bare throttle:N,M.");
            $this->assertNotContains($name, $limiters, "POST /{$route->uri()} shares the {$name} limiter with another route.");

            $limiters[$route->uri()] = $name;
        }

        // Sign-in, recovery and registration (season invite codes) post to the identity provider
        // at /auth, which throttles its own: none is left here.
        $this->assertSame([], $limiters);
    }
}
