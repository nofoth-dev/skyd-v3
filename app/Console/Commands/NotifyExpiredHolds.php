<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\User;
use App\Notifications\ProjectHoldExpiredNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Daily sweep: find projects whose `hold` window has lapsed and ping admin/PM
 * so they resume the project or extend the hold. Sent once per window —
 * `hold_notified_at` is stamped after sending and reset by the controller
 * whenever a fresh hold deadline is set.
 *
 * Wire it into cron via Laravel's scheduler (see routes/console.php); on a
 * server that means a single crontab line running `php artisan schedule:run`
 * every minute.
 */
class NotifyExpiredHolds extends Command
{
    protected $signature = 'holds:notify-expired';

    protected $description = 'Notify admins/PMs about projects whose hold deadline has passed';

    public function handle(): int
    {
        $expired = Project::query()
            ->where('status', 'hold')
            ->whereNotNull('hold_until')
            ->whereNull('hold_notified_at')
            ->whereDate('hold_until', '<=', now()->toDateString())
            ->with('client')
            ->get();

        if ($expired->isEmpty()) {
            $this->info('No expired holds.');
            return self::SUCCESS;
        }

        $recipients = User::query()
            ->where(function ($q) {
                $q->whereIn('role', ['admin', 'pm'])
                  ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['admin', 'pm']));
            })
            ->get();

        if ($recipients->isEmpty()) {
            $this->warn('Expired holds found but no admin/PM to notify.');
            return self::SUCCESS;
        }

        foreach ($expired as $project) {
            Notification::send($recipients, new ProjectHoldExpiredNotification($project));
            // Quiet save: just stamping the notify flag — no schedule recompute
            // or status guard should fire off this write.
            $project->hold_notified_at = now();
            $project->saveQuietly();
        }

        $this->info("Notified {$recipients->count()} manager(s) about {$expired->count()} expired hold(s).");

        return self::SUCCESS;
    }
}
