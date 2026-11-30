<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates the provider identity for an account registered here, through the embedded
 * provider's application-owned registration endpoint (auth-manager
 * docs/application-registration.md), and records the returned subject as the account's
 * binding.
 *
 * The account and its durable registration id are committed first, so a timeout or an
 * outage can be retried with the identical request: the provider answers a replay with the
 * same subject. `spgp:register-pending-identities` retries accounts left unbound.
 */
class ProviderRegistration
{
    public function register(User $user): bool
    {
        if ($user->oauth_subject !== null) {
            return true;
        }

        if ($user->registration_id === null) {
            $user->forceFill(['registration_id' => (string) Str::uuid()])->save();
        }

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->timeout(10)
                ->withBasicAuth((string) config('bherila-auth.oauth_client.client_id'), (string) config('bherila-auth.oauth_client.client_secret'))
                ->post($this->endpoint(), [
                    'external_id' => $user->registration_id,
                    'name' => Str::limit($user->name, 255, ''),
                    'email' => $user->email,
                    'password_hash' => $user->getAuthPassword(),
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Provider registration is unreachable; the account will be retried.', ['user_id' => $user->getKey()]);

            return false;
        }

        if (! in_array($response->status(), [200, 201], true) || ! is_string($response->json('subject')) || $response->json('subject') === '') {
            Log::warning('Provider registration was refused; the account will be retried.', ['user_id' => $user->getKey(), 'status' => $response->status()]);

            return false;
        }

        $this->bind($user, (string) $response->json('subject'));

        return true;
    }

    private function bind(User $user, string $subject): void
    {
        DB::transaction(function () use ($user, $subject): void {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if ($fresh->oauth_subject !== null && $fresh->oauth_subject !== $subject) {
                throw new RuntimeException('This account is already bound to another provider subject.');
            }

            $fresh->forceFill(['oauth_provider' => config('bherila-auth.oauth_client.provider'), 'oauth_subject' => $subject])->save();
        });

        $user->refresh();
    }

    private function endpoint(): string
    {
        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').'/api/application-identities';
    }
}
