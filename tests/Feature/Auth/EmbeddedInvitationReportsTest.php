<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\RegisteredApplication;
use BWH\AuthManager\Models\User as ProviderUser;
use BWH\AuthManager\Services\InvitationAgent\Grant;
use Tests\Support\EmbeddedAuthTestCase;

class EmbeddedInvitationReportsTest extends EmbeddedAuthTestCase
{
    public function test_the_release_runs_a_report_under_the_mount_only_for_a_current_provider_grant(): void
    {
        $url = '/auth/api/mcp/invitations';
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'execute', 'arguments' => ['code' => '() => invitations.call("manage")'],
        ]];
        $this->actingAs(User::factory()->admin()->create())->postJson($url, $body)->assertUnauthorized();

        $context = app(EmbeddedContext::class);
        [$admin, $application, $token] = $context->run(static function (): array {
            $application = RegisteredApplication::create(['key' => 'example', 'name' => 'Example', 'launch_url' => self::ORIGIN, 'enabled' => true]);
            $admin = ProviderUser::factory()->create(['user_role' => 'admin']);

            return [$admin, $application, app(Grant::class)->issue($admin, $application)];
        });
        $headers = ['Authorization' => 'Bearer '.$token];
        $response = $this->freshRequest()->postJson($url, $body, $headers)->assertOk();
        $result = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('/auth/admin/applications?app=example', $result['result']['path']);

        $context->run(static fn () => app(Grant::class)->revoke($admin, $application));
        $this->freshRequest()->postJson($url, $body, $headers)->assertUnauthorized();
    }
}
