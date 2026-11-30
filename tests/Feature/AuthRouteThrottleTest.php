<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\AppServiceProvider;
use BWH\Auth\Models\AuthAuditLog;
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
 * The guest auth form posts in routes/web.php are throttled, each in its own
 * named limiter, and password login also honours the auth package's lockout.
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

        $this->assertSame([
            'forgot-password' => AppServiceProvider::FORGOT_PASSWORD_LIMITER,
            'login' => AppServiceProvider::LOGIN_LIMITER,
            'register' => AppServiceProvider::REGISTER_LIMITER,
            'reset-password' => AppServiceProvider::RESET_PASSWORD_LIMITER,
        ], collect($limiters)->sortKeys()->all());
    }

    public function test_successful_login_still_works(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        $this->postFrom('198.51.100.20', '/login', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_succeeds_after_failures_below_the_limit(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->assertNotThrottled($this->postFrom('198.51.100.21', '/login', [
                'email' => 'member@example.test',
                'password' => 'wrong-password',
            ]));
        }

        $this->postFrom('198.51.100.21', '/login', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_is_throttled_per_email_and_ip_after_five_attempts(): void
    {
        User::factory()->create(['email' => 'member@example.test']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertNotThrottled($this->postFrom('198.51.100.22', '/login', [
                'email' => 'member@example.test',
                'password' => 'wrong-password',
            ]));
        }

        $response = $this->postFrom('198.51.100.22', '/login', [
            'email' => 'member@example.test',
            'password' => 'password',
        ]);

        $this->assertThrottled($response, '/login');
        $response->assertHeader('Retry-After');
        $response->assertSessionHasInput('email', 'member@example.test');
        $this->assertNull(session()->getOldInput('password'));
        $this->assertGuest();
        // The throttled request never reached the controller.
        $this->assertSame(5, AuthAuditLog::query()->where('event', AuthAuditLog::EVENT_LOGIN_FAILED)->count());
        $this->assertSame(0, AuthAuditLog::query()->where('event', AuthAuditLog::EVENT_LOGIN_BLOCKED)->count());
    }

    public function test_login_email_bucket_folds_case(): void
    {
        foreach (['member@example.test', 'Member@Example.test', 'MEMBER@EXAMPLE.TEST', 'member@EXAMPLE.test', 'Member@example.test'] as $email) {
            $this->assertNotThrottled($this->postFrom('198.51.100.23', '/login', ['email' => $email, 'password' => 'wrong-password']));
        }

        $this->assertThrottled(
            $this->postFrom('198.51.100.23', '/login', ['email' => 'member@example.test', 'password' => 'wrong-password']),
            '/login',
        );
    }

    public function test_login_email_bucket_does_not_block_the_same_account_from_another_ip(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postFrom('198.51.100.24', '/login', ['email' => 'member@example.test', 'password' => 'wrong-password']);
        }

        $this->assertThrottled(
            $this->postFrom('198.51.100.24', '/login', ['email' => 'member@example.test', 'password' => 'password']),
            '/login',
        );

        $this->postFrom('203.0.113.24', '/login', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_is_throttled_per_ip_after_twenty_attempts_across_emails(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->assertNotThrottled($this->postFrom('198.51.100.25', '/login', [
                'email' => "member{$attempt}@example.test",
                'password' => 'wrong-password',
            ]));
        }

        $this->assertThrottled(
            $this->postFrom('198.51.100.25', '/login', ['email' => 'another@example.test', 'password' => 'wrong-password']),
            '/login',
        );

        // Another source is unaffected.
        $this->assertNotThrottled(
            $this->postFrom('203.0.113.25', '/login', ['email' => 'another@example.test', 'password' => 'wrong-password']),
        );
    }

    public function test_throttled_json_login_returns_429(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.26'])
                ->postJson('/login', ['email' => 'member@example.test', 'password' => 'wrong-password']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.26'])
            ->postJson('/login', ['email' => 'member@example.test', 'password' => 'wrong-password'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('errors.email.0', fn (string $message): bool => str_starts_with($message, self::THROTTLED));
    }

    public function test_package_lockout_refuses_login_after_five_failures_across_route_windows(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        // One failure a minute stays under the route limiter but inside the
        // package's 15-minute lockout window.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertNotThrottled($this->postFrom('198.51.100.27', '/login', [
                'email' => 'member@example.test',
                'password' => 'wrong-password',
            ]));
            $this->travel(61)->seconds();
        }

        $response = $this->postFrom('198.51.100.27', '/login', [
            'email' => 'member@example.test',
            'password' => 'password',
        ]);

        $response->assertRedirect('/login');
        $this->assertStringStartsWith('Too many failed login attempts.', (string) session('errors')?->first('email'));
        $this->assertGuest();
        $this->assertSame(1, AuthAuditLog::query()->where('event', AuthAuditLog::EVENT_LOGIN_BLOCKED)->count());
        $this->assertSame(0, AuthAuditLog::query()->where('event', AuthAuditLog::EVENT_LOGIN_SUCCEEDED)->count());

        // The lockout is per email + IP: the same account signs in from elsewhere.
        $this->postFrom('203.0.113.27', '/login', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_package_lockout_lifts_after_its_window(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postFrom('198.51.100.28', '/login', ['email' => 'member@example.test', 'password' => 'wrong-password']);
            $this->travel(61)->seconds();
        }

        $this->travel(16)->minutes();

        $this->postFrom('198.51.100.28', '/login', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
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

    public function test_forgot_password_is_throttled_per_email_across_ips(): void
    {
        foreach (['198.51.100.40', '198.51.100.41', '198.51.100.42'] as $ip) {
            $this->assertNotThrottled($this->postFrom($ip, '/forgot-password', ['email' => 'member@example.test'], '/forgot-password'));
        }

        $this->assertThrottled(
            $this->postFrom('198.51.100.43', '/forgot-password', ['email' => ' Member@Example.test '], '/forgot-password'),
            '/forgot-password',
        );

        // Another address from a source that has used 1 of its 10 is still allowed.
        $this->assertNotThrottled($this->postFrom('198.51.100.40', '/forgot-password', ['email' => 'another@example.test'], '/forgot-password'));
    }

    public function test_forgot_password_is_throttled_per_ip_after_ten_requests(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->assertNotThrottled($this->postFrom('198.51.100.44', '/forgot-password', ['email' => "member{$attempt}@example.test"], '/forgot-password'));
        }

        $this->assertThrottled(
            $this->postFrom('198.51.100.44', '/forgot-password', ['email' => 'another@example.test'], '/forgot-password'),
            '/forgot-password',
        );
    }

    public function test_reset_password_is_throttled_per_ip_after_ten_attempts(): void
    {
        User::factory()->create(['email' => 'member@example.test']);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->assertNotThrottled($this->postFrom('198.51.100.50', '/reset-password', $this->reset("guess-{$attempt}"), '/reset-password/x'));
        }

        $response = $this->postFrom('198.51.100.50', '/reset-password', $this->reset('guess-final'), '/reset-password/x');

        $this->assertThrottled($response, '/reset-password/x');
        $this->assertNull(session()->getOldInput('token'));
        $this->assertNull(session()->getOldInput('password'));

        $this->assertNotThrottled($this->postFrom('203.0.113.50', '/reset-password', $this->reset('guess-elsewhere'), '/reset-password/x'));
    }

    public function test_buckets_are_independent_across_routes(): void
    {
        $user = User::factory()->create(['email' => 'member@example.test']);

        // Exhaust reset-password and the per-email forgot-password bucket from one IP.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postFrom('198.51.100.60', '/reset-password', $this->reset("guess-{$attempt}"), '/reset-password/x');
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postFrom('198.51.100.60', '/forgot-password', ['email' => 'member@example.test'], '/forgot-password');
        }

        $this->assertThrottled($this->postFrom('198.51.100.60', '/reset-password', $this->reset('guess-final'), '/reset-password/x'), '/reset-password/x');
        $this->assertThrottled($this->postFrom('198.51.100.60', '/forgot-password', ['email' => 'member@example.test'], '/forgot-password'), '/forgot-password');

        // Registration and login from the same IP, for the same address, are untouched.
        $this->postFrom('198.51.100.60', '/register', $this->registration('newcomer@example.test'), '/register')
            ->assertSessionHasErrors('invite_code');
        $this->assertNotThrottled($this->postFrom('198.51.100.60', '/register', $this->registration('newcomer@example.test'), '/register'));

        $this->postFrom('198.51.100.60', '/login', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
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
