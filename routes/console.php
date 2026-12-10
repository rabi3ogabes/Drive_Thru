<?php

use Illuminate\Support\Facades\Schedule;

// Billing runs early in the morning, Doha time, before restaurants open.
Schedule::command('billing:run')
    ->when(fn (): bool => (bool) config('billing.scheduled', true))
    ->dailyAt('05:30')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping()
    ->onOneServer();

// Held orders go to the kitchen at their start time (a queued job does it on time; this is the safety net).
Schedule::command('orders:release')->everyMinute()->withoutOverlapping()->onOneServer();

// Late orders and guests waiting at the window: the branch team is alerted once per order.
Schedule::command('ops:alerts')->everyMinute()->withoutOverlapping()->onOneServer();

// Webhook retries with backoff (first attempts go straight to the queue).
Schedule::command('webhooks:retry')->everyMinute()->withoutOverlapping()->onOneServer();

// Outside providers failing most calls: alert the platform admins (at most hourly per provider).
Schedule::command('providers:watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Unpaid online orders: checked with the provider, then paid or cancelled.
Schedule::command('payments:expire')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Loyalty: expire old points and wallet rewards, move guests between tiers (quiet hours, Doha time).
Schedule::command('loyalty:maintain')->dailyAt('03:30')->timezone('Asia/Qatar')->withoutOverlapping()->onOneServer();

// Birthday gifts land in the morning, Doha time (each restaurant's own day decides who is due).
Schedule::command('loyalty:birthdays')->dailyAt('06:00')->timezone('Asia/Qatar')->withoutOverlapping()->onOneServer();

Schedule::command('crm:segments')->dailyAt('04:00')->timezone('Asia/Qatar')->withoutOverlapping()->onOneServer();

// Campaigns: start due ones and send the next slice (30 a minute per restaurant, never in quiet hours).
Schedule::command('campaigns:send')->everyMinute()->withoutOverlapping()->onOneServer();

// Test mode: a test order every 5 minutes for restaurants the platform team put in test mode.
Schedule::command('test-mode:tick')->everyMinute()->withoutOverlapping(10)->onOneServer();

Schedule::command('pager:expire')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

Schedule::command('model:prune')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
