# Embedded sign-in

`AUTH_SIGN_IN` chooses how people sign in:

| Mode | Who checks credentials | Served here |
|---|---|---|
| `local` (default) | This application: passwords, passkeys and reset links | `/login`, `/forgot-password`, `/reset-password`, the package's passkey and two-factor endpoints |
| `embedded` | The identity provider ([`bherila/auth-manager`](https://github.com/bherila/auth-manager)) mounted at `/auth` | `/login` (a redirect to the provider), `/oauth/callback`, `/logout` |

Registration stays at `/register` in both modes. Its invite code and confidentiality
agreement are this application's admission rules.

## How embedded sign-in works

- The provider is a Composer package that runs inside this application. It has its own
  people, sessions, signing keys and tables. Its tables live in this database under the
  `auth_manager_` prefix, and it shares no accounts with any other installation.
- This application is the provider's relying party (authorization code + S256 PKCE), through
  auth-laravel's `RelyingPartyLoginController`. Accounts are bound by
  `(users.oauth_provider, users.oauth_subject)`, never by address.
- A first sign-in never creates an account (`App\Support\EmbeddedProviderAccounts`). People
  arrive in one of two ways:
  - **Registration.** The account is committed here with a durable `registration_id`. The
    server then creates the provider identity through the provider's application-owned
    registration endpoint, passing the existing password hash, and stores the returned subject
    (`App\Services\Auth\ProviderRegistration`). If the provider can't be reached, the account
    stays unbound, and `spgp:register-pending-identities` retries it every five minutes. A
    retry repeats the identical request, so it gets back the same subject.
  - **The one-time import** of the accounts that existed before the move (below).
- The provider asks for a code it emails after each password sign-in. That code is what proves
  the address. A sign-in the provider reports unverified is refused, so someone whose address
  is unproven signs in once with password plus code before using a passkey.
- Account Settings in the navbar opens the provider's settings (`/auth/settings`), which
  owns passwords and passkeys.
- `is_admin` still authorizes this application. The provider's administrator role is
  separate (`auth-manager:user-roles <email> --add=admin`).
- Admin impersonation is a host-only session. Provider-identity enforcement
  (`BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED`) stays off until impersonation has been
  reconciled with it.

Under `local` none of this is mounted: package discovery is off for the provider and for
Passport, and `App\Providers\EmbeddedAuthServiceProvider` registers them only for `embedded`.

## Deploys

The deploy script runs `spgp:sign-in-mode --assert-deployable` after caching config. Under
`embedded` that command fails when `AUTH_MANAGER_EMBEDDED_KEYS_PATH` is unset, points inside
the application, or the keys are missing. The deploy replaces `storage/` with the release's
copy, so keys there would be wiped. Next, the script runs the application's migrations and,
only under `embedded`, `auth-manager:migrate --force`.

The scheduler (`schedule:run` every minute) must be installed for retries and the provider's
own scheduled jobs.

## Moving an installation from local to embedded

1. **Stage the provider** while the installation is still `local`. In the private runtime
   configuration, set:
   - `AUTH_MANAGER_EMBEDDED_KEYS_PATH`, a directory outside the application, mode 700;
   - `AUTH_MANAGER_PROFILE=identity`, `AUTH_MANAGER_REQUIRE_CODE_AFTER_PASSWORD=true`,
     `AUTH_MANAGER_ALLOW_CODE_ONLY_SIGN_IN=false` and `AUTH_MANAGER_ALLOW_PASSWORD_RESET=true`;
   - `OAUTH_PROVIDER=spgp`, chosen once and never changed.

   Then switch to `AUTH_SIGN_IN=embedded` in a staged copy of the configuration only.
2. **Back up** the database, the configuration and `APP_KEY`.
3. **Maintenance window.** Run `php artisan down`. Then, with the embedded configuration
   cached:
   - `php artisan auth-manager:migrate --force`, then `php artisan passport:keys` (once);
   - register this application's confidential client:
     `php artisan passport:client --name=SPGP --redirect_uri=<APP_URL>/oauth/callback`. Capture
     its id and secret into a private file, set `OAUTH_CLIENT_ID`/`OAUTH_CLIENT_SECRET`, and
     re-cache config;
   - for registration, add the application to the provider's registry with this client and set
     `AUTH_MANAGER_APPLICATION_REGISTRATION` to its key (auth-manager
     `docs/application-registration.md`);
   - dry run: `php artisan auth-manager:import-host-identities --copy-passkeys --rp-id=<host> --origin=<APP_URL>`.
     Resolve every `conflict` and `unsupported` account;
   - apply: the same command with `--apply`;
   - grant the owner the provider administrator role.
4. **Verify** before reopening:
   - password plus emailed code, then passkey, sign-in for an imported account;
   - the original dashboard and pass requests;
   - logout;
   - registration with an invite code;
   - the admin pages.

   Then run `php artisan up`.

## Rolling back

Before the import, set `AUTH_SIGN_IN=local` and re-cache config. Nothing has changed for
anyone.

After the import, accounts and password hashes are still in `users`, so `local` signs people
in again. But passwords and passkeys anyone changed at the provider since then are not copied
back, so that is a deliberate decision, not a reflex. Keep the ledger
(`local_identity_migrations`), the provider tables, the signing keys and the backups.
