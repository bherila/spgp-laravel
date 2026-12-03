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

// Under embedded sign-in, finish provider registration for any account whose identity was
// not created at registration time (an outage or a timeout). Does nothing under local sign-in.
Schedule::command('spgp:register-pending-identities')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Record the seasons people redeemed at the identity provider (docs/season-codes.md). Does
// nothing while season codes live in this application.
Schedule::command('spgp:sync-season-code-redemptions')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Keep delegated access replay storage bounded, even while delegated access is switched off.
Schedule::command('bherila-auth:prune-delegated-nonces')->daily()->onOneServer()->withoutOverlapping();
