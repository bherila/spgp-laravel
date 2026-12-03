# Season invite codes

A season invite code admits someone to this application and gives them one season. Codes start
out in this application's `invite_codes` table. Once `SPGP_PROVIDER_INVITE_CODES` is on, they live
at the identity provider embedded at `/auth` instead, as its invite codes with the season as the
code's payload (`{"season_id": 12}`).

| | In this application (off) | At the provider (on) |
|---|---|---|
| A new person | `/register`: details, password, code, agreement | `/register` sends them to `/auth/codes`. The provider emails them an invitation, which proves the address. Accepting it creates their identity and admits them. Their first sign-in here creates the account. |
| Someone already here | Redeems on the dashboard | Redeems on the dashboard, or at `/auth/codes` while signed in |
| Uses | Counted here, under the code's row lock | Counted by the provider, once per person |
| Who has a season | `invite_code_user` | `invite_code_user` for codes from the table, plus `season_code_redemptions` |
| Administration | `/admin/invites`: create, edit, archive, restore | `/admin/invites`: create and revoke at the provider. A new code's text is shown once, because the provider keeps only its hash. Codes from the table are listed as legacy and can only be archived. |
| Confidentiality agreement | Accepted at registration | Accepted once, at `/agreement`, before anything else (`EnsureAgreementAccepted`) |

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

## Switching to the provider (once)

This needs auth-manager and auth-laravel versions with application invite codes, redemptions and
application administration.

1. Deploy with `SPGP_PROVIDER_INVITE_CODES` off. The migrations add
   `users.agreement_accepted_at` (filled in for everyone already here) and
   `season_code_redemptions`.
2. Generate an RS256 key pair for application invitations, separate from the delegated access keys.
   Keep the private key outside the application, mode 600.
3. Provider settings, in the same `.env` (auth-manager's `docs/application-invitations.md`, Enabling):
   - `AUTH_MANAGER_APPLICATION_INVITATION_KEYS=spgp|spgp-inv-<yyyy-mm>|<public key path>`;
   - `AUTH_MANAGER_APPLICATION_INVITATIONS=spgp` and `AUTH_MANAGER_APPLICATION_ADMINISTRATION=spgp`;
   - then `php artisan auth-manager:application-invitations spgp --allow-client-credentials`.
4. Application settings: `BHERILA_AUTH_INVITATION_KEY_ID=spgp-inv-<yyyy-mm>` and
   `BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH=<private key path>`.
5. Turn on the provider's access list for spgp with sign-up closed. Registration now happens
   through codes:
   `php artisan auth-manager:access-lists import spgp`, then the same with `--apply --close-sign-up`.
6. Preview the move, then move the codes still in use:
   `php artisan spgp:move-invite-codes-to-provider --actor=<administrator id>`, then the same with
   `--apply`. Each code moves with the same text, the uses it has left and its season. Codes the
   provider can't take are listed and left in place: create a new code for those seasons. The
   provider accepts 6 to 32 letters and digits, and ignores dashes and spaces.
7. Set `SPGP_PROVIDER_INVITE_CODES=true` and rebuild the configuration cache.

To go back, turn `SPGP_PROVIDER_INVITE_CODES` off. Codes moved to the provider stay archived here,
so restore the ones still wanted. People keep every season they were given either way.
