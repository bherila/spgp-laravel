# Sign-in through the embedded identity provider

People sign in through an identity provider ([`bherila/auth-manager`](https://github.com/bherila/auth-manager))
embedded in this application at `/auth`. It checks passwords, emailed codes and passkeys, and owns
recovery. This application keeps only what is its own:

| Here | At the provider (`/auth`) |
|---|---|
| `/register`: a redirect to the provider's `/auth/codes`; `/agreement`, the confidentiality agreement, accepted once before anything else; which seasons people have ([season codes](season-codes.md)) | Sign-in, emailed codes, passkeys, password reset; season invite codes (`/auth/codes`), which admit people |
| `/login`: a redirect to the provider; `/oauth/callback`; `/logout` | Account settings (`/auth/settings`): password and passkeys |
| This application's admin pages (seasons, invites, pass requests), gated by `is_admin` | People (`/auth/admin/users`, which `/admin/users` redirects to): adding people, granting them this application, addresses, passwords, disabling, and through delegated access, who administers this application |

## How it works

- The provider is a Composer package registered by `App\Providers\EmbeddedAuthServiceProvider`
  (discovery is off for it and for Passport). Its people, sessions and signing keys are its own.
  Its tables live in this database under the `auth_manager_` prefix, and it shares no accounts
  with any other installation.
- This application is its relying party (authorization code + S256 PKCE) through
  auth-laravel's `RelyingPartyLoginController` (`App\Http\Controllers\Auth\ProviderLoginController`).
  Accounts are bound by `(users.oauth_provider, users.oauth_subject)`, never by address.
- **Admission is the provider's grant of this application.** Its authorize endpoint refuses
  anyone not granted it, so a granted identity's first sign-in creates the account here: first
  name and last word of the provider's name, plus the address (`App\Support\EmbeddedProviderAccounts`).
  That's how everyone gets in: someone who redeemed a season invite code at `/auth/codes`
  ([step by step](season-codes.md#getting-in-with-a-season-code)), or someone an administrator
  added in `/auth/admin/users`.
  This application never collects or stores a password. New accounts get a random,
  never-used password hash (`EmbeddedProviderAccounts` sets `Hash::make(Str::random(64))`), so
  a local password guard can never match the row.
- The provider proves an address with the code it emails after a password sign-in. A sign-in it
  reports unverified is refused, so someone whose address is unproven signs in once with
  password plus code before using a passkey.
- **Who administers this application** (`users.is_admin`) is managed from the provider's
  directory through delegated access (auth-laravel's contract v3,
  `App\Services\Auth\DelegatedApplicationAccess`). It changes only that flag.
  - A provider person with `access-manage:spgp` who is also an eligible administrator here
    (`is_admin`, and bound to the provider) can grant or remove it for others, after a recent
    sign-in. The provider now uses the shared sign-in window for delegated access changes.
    After it expires, follow **Sign in again** to return to the access page.
    The default is 15 minutes. Set `AUTH_MANAGER_FRESH_SIGN_IN_MINUTES=5`
    on the provider to keep the previous five-minute window for access changes.
    This setting also applies to other actions requiring a fresh sign-in.
  - Nobody can change their own role, and the last eligible administrator can't be removed.
  - Every change is audited on both sides.
- Admin impersonation was removed. A provider-issued replacement is specified in
  bherila/auth-manager#174 and bherila/auth-laravel#158.
- `RequireActiveProviderSession` is on the `web` group. Once enforcement is on
  (`BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED`, then a recorded cutover), a session whose person the
  provider has disabled, deleted, reset or ungranted is ended.

## Optional upstream sign-in

With federation enabled, register the **embedded provider** as a client of the upstream
directory. Use the callback displayed at `/auth/admin/federation`, including the mount prefix
(`https://app.example.test/auth/login/federation/example/callback` for key `example`).
Keep the secret in deployment configuration. The application's own `/oauth/callback` and
client credentials stay unchanged.

Start with a preferred exact-domain rule and ask before continuing. Check that a subdomain
stays local, that a matching address still offers local sign-in, and that the upstream client
has only the intended grants. A domain match offers a choice. It grants no access.
To link, continue upstream, prove the local account in the same browser and explicitly
confirm the link. Sign out of the provider and sign in again through the linked identity
to check the complete path. Keep local recovery available. Disable the rule to stop routing.

## Configuration

| Setting | Value |
|---|---|
| `OAUTH_PROVIDER` | `spgp`. It names the provider in every binding: never change it |
| `OAUTH_CLIENT_ID`, `OAUTH_CLIENT_SECRET` | This application's confidential client at the provider |
| `AUTH_MANAGER_EMBEDDED_KEYS_PATH` | A directory **outside** the application, mode 700 |
| `AUTH_MANAGER_PROFILE` | `identity` |
| `AUTH_MANAGER_REQUIRE_CODE_AFTER_PASSWORD` / `AUTH_MANAGER_ALLOW_CODE_ONLY_SIGN_IN` | `true` / `false` |
| `AUTH_MANAGER_ALLOW_PASSWORD_RESET` | `true` |
| `AUTH_MANAGER_DEFAULT_APPLICATION` | `spgp`, the registry key mapped to the client |
| `AUTH_MANAGER_APPLICATION_REGISTRATION` | Unset. This application no longer creates identities at the provider |
| Season invite codes | See [season codes](season-codes.md) |

## Delegated access setup (once)

1. Generate an RS256 key pair outside the application (mode 600):
   `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048`.
2. Provider settings (the embedded provider reads these from the same `.env`):
   - `AUTH_MANAGER_DELEGATED_ACCESS_ENABLED=true` and `AUTH_MANAGER_DELEGATED_ACCESS_WRITES_ENABLED=true`;
   - `AUTH_MANAGER_DELEGATED_ACCESS_WRITES_APPLICATIONS=spgp`;
   - `AUTH_MANAGER_DELEGATED_ACCESS_ISSUER=<APP_URL>/auth`;
   - `AUTH_MANAGER_DELEGATED_ACCESS_KEYS=spgp|spgp-<yyyy-mm>|<private key path>`;
   - `AUTH_MANAGER_DELEGATED_ACCESS_APPLICATIONS=spgp|<APP_URL>/application-access|3`.
3. Application settings:
   - `DELEGATED_ACCESS_ENABLED=true` and `DELEGATED_ACCESS_WRITES_ENABLED=true`;
   - `DELEGATED_ACCESS_PUBLIC_KEYS=spgp-<yyyy-mm>|<public key path>`.

   The issuer, endpoint and application default to `<APP_URL>/auth`, `<APP_URL>/application-access`
   and `spgp`.
4. Give the managing provider people `access-manage:spgp`
   (`auth-manager:user-roles <email> --add=access-manage:spgp`), then re-cache config.

## Invitation reports over MCP

Provider administrators can use the embedded provider's read-only invitation tools at
`/auth/api/mcp/invitations`. In **Applications**, select the application, review the
invitation tree under **Who may invite**, then choose **Connect for 10 minutes**.
The connection shares member names and referral relationships with a trusted client.
Use the displayed URL and private bearer field. Keep the token out of chats and logs.
Neither an application administrator session nor a pass request token grants this access.

The provider package includes a standalone runner. PHP workers need `proc_open` and
Node 22 or 24 on PATH, or an absolute path set in `AUTH_MANAGER_INVITATION_NODE` before
caching configuration. Connection creation checks the worker. To verify a deployment,
use **search** with `() => operations` and **execute** with
`() => invitations.call("manage")`. Expect the selected application's management path
under the mount. Revoke the connection and check that the next call returns 401.

To roll back these reports, restore the previous verified application build including
both dependency lock files, vendor packages and assets. Rebuild configuration with
owner-only permissions. The reports add no tables or entitlement writes. Keep the
provider database and both generations of redemption records in place.

## Deploys

The deploy script caches config with owner-only permissions (0600). The PHP worker must run
as that account. Before migrations, the deploy runs `spgp:check-auth-deployable`. It fails when the
signing keys are missing or inside the application, because the deploy replaces `storage/` with
the release's copy and keys there would be wiped. Then it runs this application's migrations and
`auth-manager:migrate --force`. The scheduler (`schedule:run` every minute) must be installed,
for the season-code redemption feed, accounts merged at the provider and the provider's own scheduled jobs.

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
