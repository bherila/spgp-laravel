<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Http\Middleware\EnsureCredentialVersion;
use BWH\AuthManager\Http\Middleware\RequireRecentPasskeyAuthentication;
use BWH\AuthManager\Models\IdentityMerge;
use BWH\AuthManager\Models\User as ProviderUser;
use BWH\AuthManager\Services\IdentityMerges;
use BWH\AuthManager\Services\ProviderAdministrators;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Tests\Support\EmbeddedAuthTestCase;

class EmbeddedIdentityMergeTest extends EmbeddedAuthTestCase
{
    public function test_an_account_follows_a_merge_at_the_provider(): void
    {
        $this->registerClient();
        $this->answerOwnRequests();
        $provider = app(EmbeddedContext::class);
        [$old, $kept] = $provider->run(fn (): array => ProviderUser::factory()->count(2)->create(['user_role' => 'user'])->all());
        $account = User::factory()->create(['oauth_provider' => 'spgp', 'oauth_subject' => $old->providerSubject()]);

        $provider->run(function () use ($old, $kept): void {
            $admin = ProviderUser::factory()->create(['user_role' => 'admin'])->fresh();
            $request = Request::create('/');
            $request->setLaravelSession($session = $this->app['session']->driver('array'));
            $session->put([
                EnsureCredentialVersion::SESSION_KEY => (int) $admin->credential_version,
                RequireRecentPasskeyAuthentication::SESSION_KEY => ['user_id' => (string) $admin->id, 'authenticated_at' => now()->timestamp],
            ]);
            $revisions = app(ProviderAdministrators::class);
            app(IdentityMerges::class)->merge($request, $admin, $kept, $old, $revisions->revision($kept->fresh()), $revisions->revision($old->fresh()));
        });
        $this->artisan('bherila-auth:consume-identity-merges')->assertSuccessful();

        $this->assertSame($kept->providerSubject(), $account->refresh()->oauth_subject);
        $this->assertNotNull($provider->run(fn () => IdentityMerge::query()->sole()->clients()->sole()->acknowledged_at));
    }

    public function test_merges_are_read_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'consume-identity-merges'));

        $this->assertSame('*/5 * * * *', $event->expression);
    }

    /** This application asks the provider over HTTP although both are the same server; here that is this test. */
    private function answerOwnRequests(): void
    {
        Http::fake([self::ORIGIN.'/auth/*' => function (OutgoingRequest $outgoing) {
            $outer = $this->app['request'];
            $request = Request::create($outgoing->url(), $outgoing->method(), server: [
                'HTTP_AUTHORIZATION' => $outgoing->header('Authorization')[0] ?? '',
                'HTTP_ACCEPT' => 'application/json',
            ], content: $outgoing->body());
            $answer = $this->app->make(Kernel::class)->handle($request);
            $this->app->instance('request', $outer);
            Facade::clearResolvedInstance('request');

            return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Type' => 'application/json']);
        }]);
    }
}
