<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daily: delete Sanctum tokens that expired more than 24 hours ago.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Daily: delete rows of every Prunable model (idempotency keys older than 24h,
// sales exports older than 7 days together with their CSV files).
Schedule::command('model:prune')->daily();

// Every 15 minutes: cancel orders left unpaid for 24h and restock them.
// withoutOverlapping: a slow run is never joined by a second one (lock expires
// after 30 min if the process dies). onOneServer: with several app servers,
// only one runs it (needs a shared cache with locks: database/redis).
Schedule::command('orders:expire-unpaid --hours=24')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer();

// Queue housekeeping: finished batches after 2 days, unfinished/cancelled after 3,
// failed jobs after 7 days (long enough to inspect and retry them first).
Schedule::command('queue:prune-batches --hours=48 --unfinished=72 --cancelled=72')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();

// Promote an existing user to admin: php artisan app:make-admin you@example.com
Artisan::command('app:make-admin {email}', function (string $email) {
    $user = User::where('email', $email)->first();

    if (! $user) {
        $this->error("No user found with email {$email}.");

        return 1;
    }

    $user->forceFill(['is_admin' => true])->save();
    $this->info("{$email} is now an admin.");

    return 0;
})->purpose('Grant admin rights to a user');
