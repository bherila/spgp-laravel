<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The guest form post left in routes/web.php (registration) is throttled in its own named
 * limiter. Sign-in and recovery belong to the identity provider at /auth.
 */
class AuthRouteThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const string THROTTLED = 'Too many attempts.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Mail::fake();
        Notification::fake();
    }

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

        // Sign-in and recovery post to the identity provider at /auth, which throttles its own.
        $this->assertSame([
            'register' => AppServiceProvider::REGISTER_LIMITER,
        ], collect($limiters)->sortKeys()->all());
    }

    public function test_register_is_throttled_per_ip_after_ten_attempts(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postFrom('198.51.100.30', '/register', $this->registration("member{$attempt}@example.test"), '/register')
                ->assertSessionHasErrors('invite_code');
        }

        $response = $this->postFrom('198.51.100.30', '/register', $this->registration('another@example.test'), '/register');

        $this->assertThrottled($response, '/register');
        $response->assertSessionHasInput('first_name', 'Test');
        $response->assertSessionHasInput('invite_code', 'NOT_A_CODE');
        $this->assertNull(session()->getOldInput('password'));
        $this->assertNull(session()->getOldInput('password_confirmation'));
        $this->assertDatabaseMissing('users', ['email' => 'another@example.test']);

        $this->postFrom('203.0.113.30', '/register', $this->registration('another@example.test'), '/register')
            ->assertSessionHasErrors('invite_code');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function postFrom(string $ip, string $uri, array $data, string $from = '/login'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->from($from)->post($uri, $data);
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertThrottled(TestResponse $response, string $from): void
    {
        $response->assertRedirect($from);
        $this->assertStringStartsWith(self::THROTTLED, (string) session('errors')?->first('email'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertNotThrottled(TestResponse $response): void
    {
        $this->assertNotSame(429, $response->getStatusCode());
        $this->assertStringNotContainsString(self::THROTTLED, (string) session('errors')?->first('email'));
    }

    /**
     * @return array<string, string>
     */
    private function registration(string $email): array
    {
        return [
            'first_name' => 'Test',
            'last_name' => 'Member',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'NOT_A_CODE',
            'agreement' => 'on',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function reset(string $token): array
    {
        return [
            'token' => $token,
            'email' => 'member@example.test',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ];
    }
}
