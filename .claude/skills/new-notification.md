# new-notification

Scaffold a new database notification (the bell). 12 existing classes in `app/Notifications/` — always read the closest one first.

## The real pattern (from TaskOpenedNotification)

```php
<?php

namespace App\Notifications;

use App\Models\WorkflowTask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class YourNewNotification extends Notification
{
    use Queueable;

    public function __construct(public WorkflowTask $task) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $project = $this->task->workflow?->project;
        return [
            'task_id'      => $this->task->id,
            'task_name'    => $this->task->name,
            'project_id'   => $project?->id,
            'project_name' => $project?->name,
            'client_name'  => $project?->client?->name,
            'message'      => sprintf('%s ... on %s.', $this->task->name, $project?->name ?? 'a project'),
        ];
    }
}
```

Notes on the payload:
- Rich contextual ids/names + a human `message` — NOT a generic kind/url envelope. Some classes add a `kind` (e.g. payment routing) — match the precedent of whichever existing class is closest to your use case, and check how `layout.blade.php`/`NotificationController` consume the fields before adding new ones.
- `database` channel only.

## Dispatching — pick the right spot and signal

| Trigger | Where | Precedent |
|---------|-------|-----------|
| automatic on model change | the model's `saved` hook | `TaskAssignedNotification` (assignee flipped — fires even on locked rows), `TaskOpenedNotification` (status open + assignee changed) — these are DISTINCT signals; don't merge them |
| engineer finished, manager must act | helper called from `saved` | `notifyReadyToClose()` → all admin/PM (primary OR secondary role) |
| financial event | helper on open | `notifyAccountantIfFinancial()` → all accountants |
| scheduled reminder | console command in `app/Console/Commands/` + `routes/console.php` schedule | `NotifyCoordinationCycles`, `NotifyExpiredHolds` (both dailyAt 08:00; need system cron running `schedule:run`) |

Audience query precedent (role + secondary roles):
```php
$recipients = User::where('role', 'accountant')
    ->orWhereHas('secondaryRoles', fn ($q) => $q->where('role', 'accountant'))
    ->get();
Notification::send($recipients, new YourNewNotification($task));
```

## INSERT gotcha
On INSERT, `getChanges()` is empty — hooks use `$task->wasRecentlyCreated` to detect "assigned at creation". Replicate that if your notification should fire on create.

## Reminder-cycle notifications (recurring)
Follow NotifyCoordinationCycles: anchor on a timestamp (`coordination_notified_at ?? employee_done_at`), re-stamp the anchor on every send so it recurs, clear the anchor when the underlying state resets (see the `saving` hooks on WorkflowTask/Subtask). Add the command to `routes/console.php`.

## Test it
```bash
php artisan tinker --execute="
\$u = App\Models\User::first();
\$t = App\Models\WorkflowTask::with('workflow.project.client')->first();
\$u->notify(new App\Notifications\YourNewNotification(\$t));
dump(\$u->notifications()->first()->data);"
```
Then check the bell renders it (`/notifications` + the dropdown in layout.blade.php — confirm your payload keys match what the Blade reads).
