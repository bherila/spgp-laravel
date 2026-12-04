<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── Scheduler ────────────────────────────────────────────────────────────────
Schedule::command('bherila-auth:prune-audit-log')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

// Record the seasons people redeemed at the identity provider (docs/season-codes.md).
Schedule::command('spgp:sync-season-code-redemptions')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Keep delegated access replay storage bounded, even while delegated access is switched off.
Schedule::command('bherila-auth:prune-delegated-nonces')->daily()->onOneServer()->withoutOverlapping();
