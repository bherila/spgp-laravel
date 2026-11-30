# Sign-in through the embedded identity provider

People sign in through an identity provider ([`bherila/auth-manager`](https://github.com/bherila/auth-manager))
embedded in this application at `/auth`. It checks passwords, emailed codes and passkeys, and owns
recovery. This application keeps only what is its own:

| Here | At the provider (`/auth`) |
|---|---|
| `/register`: invite code and confidentiality agreement | Sign-in, emailed codes, passkeys, password reset |
| `/login`: a redirect to the provider; `/oauth/callback`; `/logout` | Account settings (`/auth/settings`): password and passkeys |
| `is_admin` and this application's admin pages | Provider administration (`/auth/admin/users`): addresses, passwords, roles |
| Admin impersonation (a host-only session) | |

## How it works

- The provider is a Composer package registered by `App\Providers\EmbeddedAuthServiceProvider`
  (discovery is off for it and for Passport). Its people, sessions and signing keys are its own.
  Its tables live in this database under the `auth_manager_` prefix, and it shares no accounts
  with any other installation.
- This application is its relying party (authorization code + S256 PKCE) through
  auth-laravel's `RelyingPartyLoginController` (`App\Http\Controllers\Auth\ProviderLoginController`).
  Accounts are bound by `(users.oauth_provider, users.oauth_subject)`, never by address.
- A first sign-in never creates an account (`App\Support\EmbeddedProviderAccounts`). People
  arrive through **registration**: the account is committed here with a durable
  `registration_id`, then the server creates the provider identity through the provider's
  application-owned registration endpoint, passing the existing password hash, and stores the
  returned subject (`App\Services\Auth\ProviderRegistration`). The admin create endpoint and
  `user:create` do the same. If the provider can't be reached, the account stays unbound, and
  `spgp:register-pending-identities` retries it every five minutes. A retry repeats the
  identical request, so it gets back the same subject.
- The provider proves an address with the code it emails after a password sign-in. A sign-in it
  reports unverified is refused, so someone whose address is unproven signs in once with
  password plus code before using a passkey.
- The admin user editor here can't change a sign-in address or password. Those are changed at
  `/auth/admin/users`.
- Provider-identity enforcement (`BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED`) stays off until
  admin impersonation has been reconciled with it.

## Configuration

| Setting | Value |
|---|---|
| `OAUTH_PROVIDER` | `spgp`. It names the provider in every binding: never change it |
| `OAUTH_CLIENT_ID`, `OAUTH_CLIENT_SECRET` | This application's confidential client at the provider |
| `AUTH_MANAGER_EMBEDDED_KEYS_PATH` | A directory **outside** the application, mode 700 |
| `AUTH_MANAGER_PROFILE` | `identity` |
| `AUTH_MANAGER_REQUIRE_CODE_AFTER_PASSWORD` / `AUTH_MANAGER_ALLOW_CODE_ONLY_SIGN_IN` | `true` / `false` |
| `AUTH_MANAGER_ALLOW_PASSWORD_RESET` | `true` |
| `AUTH_MANAGER_APPLICATION_REGISTRATION`, `AUTH_MANAGER_DEFAULT_APPLICATION` | `spgp`, the registry key mapped to the client |

## Deploys

After caching config, the deploy script runs `spgp:check-auth-deployable`. It fails when the
signing keys are missing or inside the application, because the deploy replaces `storage/` with
the release's copy and keys there would be wiped. Then it runs this application's migrations and
`auth-manager:migrate --force`. The scheduler (`schedule:run` every minute) must be installed,
for registration retries and the provider's own scheduled jobs.

## History: the move from local accounts (2026-11-30)

Until 2026-11-30 this application checked passwords and passkeys itself. The move:

1. **Embed** (#111): the provider was added behind an `AUTH_SIGN_IN` switch.
2. **Rehearse** the import on a copy of the production database.
3. **Cut over** in a short maintenance window:
   - provider migrations and signing keys;
   - the confidential client and the `spgp` registry entry;
   - `auth-manager:import-host-identities --copy-passkeys`: every account was moved with its
     password hash (subject = local id) and passkeys, with one ledger row each in
     `local_identity_migrations`;
   - the owner was granted provider admin.
4. **Remove** the local login, reset and passkey code, and the switch, here.

`config/auth-manager-embedded.php` still describes the users table, so rerunning the import
verifies it (every account reports `unchanged`). Keep the ledger, the provider tables, the
signing keys and the backups.

## Rolling back

Local sign-in no longer exists in this code. Going back means reverting this change, so that
`AUTH_SIGN_IN=local` works again: the original password hashes are still in `users`. Passwords
and passkeys anyone changed at the provider since the move would not carry back, so that is a
deliberate decision, not a reflex.
