# coordination-cycle

Debug or extend the coordination reminder system — "the engineer finished, the manager hasn't decided, nag every N days".

## How it works (exact, source-verified)

1. **Duration**: `tsrs.notification_cycle` (days). Null = this TSR never reminds.
2. **Anchor**: `coordination_notified_at ?? employee_done_at` — the first reminder counts from when the engineer marked their part done; each send re-stamps `coordination_notified_at`, so it RECURS every cycle until resolved.
3. **Anchor lifecycle** (the `saving` hooks on WorkflowTask AND Subtask):
   - `employee_status` → 'done': `employee_done_at ??= now()` (first stamp wins).
   - `employee_status` leaves 'done' (reopen): **BOTH** `employee_done_at` and `coordination_notified_at` are cleared — a stale notified-at would otherwise pre-empt the fresh done-stamp and nag prematurely on the next done.
4. **Command**: `coordination:notify-cycles` (`app/Console/Commands/NotifyCoordinationCycles.php`), scheduled `dailyAt('08:00')` in `routes/console.php` — **requires the system cron running `php artisan schedule:run`** (prod: `/etc/cron.d/skydv3`). Sends `CoordinationCycleDueNotification` to admin/PM. Subtasks resolve the cycle from their own TSR, falling back to the parent's TSR.
5. **`coordination_sent`** — manual "data sent to client/third party" boolean toggled by admin/PM (PATCH /tasks/{id}, manager branch only). Display/filter flag on `/coordination`.
6. **Deliberately NOT schedule fields**: `coordination_sent`, `coordination_notified_at`, `employee_done_at` are excluded from the `saved`-hook watch lists — toggling them must never trigger a P/Q/S recompute. Keep it that way.
7. **`/coordination`** (admin/PM, `CoordinationController`) — cross-project board: current open task + next per project, reminder state.

## Debug: "reminder didn't fire"
```bash
php artisan tinker --execute="
\$t = App\Models\WorkflowTask::with('tsr')->find(ID);
dump([
  'employee_status' => \$t->employee_status,
  'status' => \$t->status,
  'employee_done_at' => \$t->employee_done_at?->toDateTimeString(),
  'coordination_notified_at' => \$t->coordination_notified_at?->toDateTimeString(),
  'cycle_days' => \$t->tsr?->notification_cycle,
  'anchor' => (\$t->coordination_notified_at ?? \$t->employee_done_at)?->toDateTimeString(),
]);"
```
Checklist, in order:
1. `notification_cycle` null → no reminders by design (set it on /tsr-page).
2. `employee_done_at` null → engineer never marked done (or it was reopened — see anchor lifecycle).
3. anchor + cycle days still in the future → not due yet.
4. Task already settled (`done`/`skipped`) or decision recorded → command skips it.
5. Cron: `schedule:run` actually executing? Locally: `php artisan schedule:run` manually; prod: check `/etc/cron.d/skydv3` + `php artisan schedule:list`.
6. Dry-run the command: `php artisan coordination:notify-cycles` and read its output ("No coordination cycles due." vs sends).

## Debug: "reminder fires too often / too early"
- A stale `coordination_notified_at` surviving a reopen would do this — but the `saving` hook clears it; if you see one, the row was written with `saveQuietly`/raw SQL bypassing the hook. Clear it manually and find the bypassing writer.
- Two TSRs (subtask's own vs parent's) with different cycles: the subtask's own TSR wins; the parent's is only a fallback.

## Extending (e.g., remind a different audience, different anchor)
Follow the command's structure: gather units (tasks + subtasks with eager-loaded `tsr:id,name,notification_cycle`), compute `anchor + cycle ≤ now`, notify, **re-stamp the anchor in the same pass** (idempotence across the daily runs). Schedule in `routes/console.php`. Test with `Carbon::setTestNow` advancing past the cycle boundary — see `tests/Feature/CoordinationTest.php` for the existing patterns.
