# Season invite codes

A season invite code admits someone to this application and gives them one season. Codes live at
the identity provider embedded at `/auth`, as its invite codes with the season as the code's
payload (`{"season_id": 12}`). The provider never knows what a season is: this application reads
the payload and decides who has which season.

| | |
|---|---|
| A new person | `/register` sends them to `/auth/codes`. The provider emails them an invitation, which proves the address. Accepting it creates their identity and admits them. Their first sign-in here creates the account ([step by step](#getting-in-with-a-season-code)). |
| Someone already here | Redeems at `/auth/codes` while signed in, or in the dashboard's code box, which it shows only when it lists no seasons |
| Uses | Counted by the provider, once per person |
| Who has a season | `season_code_redemptions`, plus `invite_code_user` for the legacy codes below, archived or not ([what that gives](#what-a-season-gives)) |
| Administration | `/admin/invites`: create and revoke at the provider. A new code's text is shown once, because the provider keeps only its hash. |
| Confidentiality agreement | Accepted once, at `/agreement`, before anything else (`EnsureAgreementAccepted`) |

This application collects no passwords: the provider owns credentials ([embedded auth](embedded-auth.md)).

## Choosing the right code

The user and admin MCP servers handle pass requests. Assigning a pass code there does
not invite a user or grant a season. To invite someone for a season, choose the season
in `/admin/invites` and use the registration flow below. A provider client grant alone
does not record a season redemption.

The [embedded provider](embedded-auth.md) issues and revokes the invite code. This
application checks the season payload and records the entitlement. Keep the one-time
display of the code in the admin browser and out of agent conversations and logs.

## Invitation tree and redemption history

On `/admin/invites`, select a report to load it. Both reports are read-only and restricted to
application administrators. Provider administration requires its own administrator session.

- **Invitation tree** follows the provider's first admissions. It shows only people with a
  matching local account and provider subject. A missing inviter leaves a root. Later
  redemptions never reassign a member. The tree checks up to 2,500 admissions and refuses
  to show partial counts when a page fails or the limit is exceeded.
- **Redemption history** shows 50 local records per page, including archived legacy codes
  and provider redemptions recorded before revocation. Legacy timestamps may reflect the
  creation of the account. This report remains available when the provider cannot be read.

Codes created through this application have no owner. Creating a code does not make the
administrator its inviter. Where attribution is needed, a provider administrator can use the
provider's application access API to create a code with both an eligible owner and a payload
such as `{"season_id": 12}`. The owner is credited only when that code admits the person for
the first time. The season comes from the redemption regardless of who originally invited them.

Use the **invitation permissions and limits** link to inspect the application's invite rules
at the provider. Those rules do not replace this application's administrator requirement for
managing season codes. Neither report changes any code, permission or season.

## Getting in with a season code

1. The person opens `/register`, usually from a link carrying the code (`/register?code=<code>`), or
   the provider's `/auth/codes` directly. `/register` redirects to `/auth/codes`, with the code
   filled in when the link carries one (`AuthController::showRegister`). Someone already signed in
   here goes to `/dashboard` instead.
2. At `/auth/codes` they enter the code and their email address. The provider emails an invitation
   to that address. A code that is unknown, revoked, expired or used up gets one answer, "That code
   is not valid".
3. They open the invitation. Someone new has a six-digit code emailed to the same address and
   enters it with their name and a password: that creates their identity at the provider, with the
   address verified. Someone who already has an identity with that address signs in to it instead.
   Accepting checks the code again, spends one use and grants them this application.
4. They sign in at `/login`, which goes to the provider and back to `/oauth/callback`. The first
   sign-in creates their account here (`App\Support\EmbeddedProviderAccounts`) and reads their
   redemptions from the provider, which records the code's season
   ([below](#how-redemptions-reach-this-application)).
5. `/agreement` asks them, once, to accept the confidentiality agreement (`EnsureAgreementAccepted`
   guards every other signed-in page and session API route). Then `/dashboard` lists the season.

Someone the provider signs in who has no account here, and could not be given one, is sent to
`/auth/codes` (`ProviderLoginController::unknownIdentityResponse`).

Someone already here redeems another code either way:

- at `/auth/codes`, signed in at the provider: the code is spent at once, and the season reaches
  this application at their next sign-in or the next scheduled read;
- in the dashboard's code box (`POST /api/dashboard/redeem-invite`, ten a minute), which the
  dashboard shows only when it lists no seasons: the season is recorded at once. An account not
  yet bound to the provider is asked to sign out and in again first.

## What a season gives

Season access is decided here, never at the provider. Everyone signed in sees, on the dashboard,
every season that has started and not passed its final deadline, every season starting within
three months, and every season they have a pass request in. A season code, or a legacy code, adds
its season to that list whatever its dates (`DashboardController::buildSeasonData`).
Administrators see every season.

Only that list reads codes. The season's Q&A page, the request form's list of seasons and the pass
request APIs don't.

## How redemptions reach this application

The provider records each person once per code, wherever they redeemed it. Each redemption is
recorded here as one row per person and code (`App\Services\SeasonCodes\SeasonCodeRedemptions`),
from three places, each idempotent:

1. the dashboard's redemption, from the provider's answer;
2. sign-in (`ProviderLoginController::afterSignIn`), which reads that person's redemptions, so a
   first sign-in after redeeming at `/auth/codes` lands with the season;
3. `spgp:sync-season-code-redemptions`, every five minutes, reading the provider's feed onward from
   a cursor kept in the cache.

A provider outage never stops a sign-in. The next scheduled read catches up. A redemption whose
payload names no season here is ignored.

## Legacy codes

Codes used to live in this application's `invite_codes` table, with redemptions in
`invite_code_user`. None of them admits anyone now. The people who redeemed one keep its season,
whether or not the code is archived. `/admin/invites` lists them as legacy, and they can only be
archived, which takes them off the list. `spgp:move-invite-codes-to-provider` moves the ones
still in use to the provider, once (below).

## At the next deploy (once)

The release that made provider codes the only mode removed local registration and the
`SPGP_PROVIDER_INVITE_CODES` switch. It needs auth-manager and auth-laravel versions with
application invite codes, redemptions and application administration.

1. **Before deploying**, on the release still running, finish any account registered here whose
   provider identity was never created: `php artisan spgp:register-pending-identities`, until it
   reports none waiting. The command goes away with this release. Any account still unbound
   afterwards is linked once the person has an identity at the provider:
   `php artisan oauth:bind-subject <user id> <subject>`, after confirming out of band that they
   are the same person.
2. Deploy. The migrations add `users.agreement_accepted_at` (filled in for everyone already here)
   and `season_code_redemptions`, if an earlier release has not already.
3. Generate an RS256 key pair for application invitations, separate from the delegated access keys.
   Keep the private key outside the application, mode 600.
4. Provider settings, in the same `.env` (auth-manager's `docs/application-invitations.md`, Enabling):
   - `AUTH_MANAGER_APPLICATION_INVITATION_KEYS=spgp|spgp-inv-<yyyy-mm>|<public key path>`;
   - `AUTH_MANAGER_APPLICATION_INVITATIONS=spgp` and `AUTH_MANAGER_APPLICATION_ADMINISTRATION=spgp`;
   - unset `AUTH_MANAGER_APPLICATION_REGISTRATION`: this application no longer creates identities;
   - then `php artisan auth-manager:application-invitations spgp --allow-client-credentials`.
5. Application settings: `BHERILA_AUTH_INVITATION_KEY_ID=spgp-inv-<yyyy-mm>` and
   `BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH=<private key path>`. Remove
   `SPGP_PROVIDER_INVITE_CODES`, which nothing reads now, and rebuild the configuration cache.
6. Turn on the provider's access list for spgp with sign-up closed. Registration now happens
   through codes:
   `php artisan auth-manager:access-lists import spgp`, then the same with `--apply --close-sign-up`.
7. Preview the move, then move the codes still in use:
   `php artisan spgp:move-invite-codes-to-provider --actor=<administrator id>`, then the same with
   `--apply`. Each code moves with the same text, the uses it has left and its season, and is
   archived here. Codes the provider can't take are listed and left in place: create a new code
   for those seasons. The provider accepts 6 to 32 letters and digits, and ignores dashes and
   spaces. People keep every season they were given either way.

There is no switch back. Going back means reverting the release.
