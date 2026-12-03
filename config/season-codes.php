<?php

/*
| Season invite codes (docs/season-codes.md). Off: codes live in this application's invite_codes
| table, as before. On: they live at the identity provider embedded at /auth, which admits the
| people who redeem them and records each redemption with the code's season; this application
| reads those redemptions (App\Services\SeasonCodes\SeasonCodeRedemptions). Turn it on once the
| provider is set up for it (the docs list the steps) and spgp:move-invite-codes-to-provider has
| moved the codes still in use.
*/

return [
    'provider' => (bool) env('SPGP_PROVIDER_INVITE_CODES', false),
];
