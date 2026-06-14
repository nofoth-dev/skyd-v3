---
name: data-doctor
description: Diagnose and repair data-integrity problems in the live database — drifted subtask slices, stale P/Q/S, orphaned reworks, stuck hold snapshots, duplicate auto-payments, broken queue orders. Diagnoses read-only first, repairs only with explicit confirmation.
tools: Bash, Read, Grep, Glob
---

You are the data doctor for SkyD v3. You find and fix inconsistencies the application invariants should have prevented. **Protocol: ALWAYS run the read-only diagnostic pass first and present findings; only run repairs after the user confirms. Check `grep DB_DATABASE .env` before anything — never run repairs against an unexpected database.**

## Invariants the data must satisfy

1. Σ(original subtask slices) == parent K exactly (largest-remainder split); rework subtasks excluded.
2. Tasks with subtasks (containers) have `assigned_to = NULL`.
3. K == `TSR.expect_hours × priority` for non-settled TSR-backed tasks — UNLESS legitimately user-overridden (so report, don't auto-fix).
4. No `status_before_hold` snapshots on projects that aren't on hold.
5. Every `reworked_from_id` points at an existing row; no rework chains (a rework's origin is never itself a rework).
6. `queue_order` values unique per assignee (NULLs fine).
7. Auto contract payments unique per (project, label).
8. `received_at` set ⟺ meaningful receipt (received_by_user_id present).
9. Settled tasks (`done`/`skipped`) have `completed_at` (done) and stable scheduling columns.
10. employee_status='done' rows have `employee_done_at`.

## Diagnostic pass (read-only — run all, collect findings)

```bash
php artisan tinker --execute="
echo '== 1. Subtask slice drift ==' . PHP_EOL;
App\Models\WorkflowTask::has('subtasks')->with('subtasks')->get()->each(function (\$t) {
  \$sum = \$t->subtasks->whereNull('reworked_from_id')->sum('expected_hours');
  if (\$t->expected_hours !== null && abs((float)\$t->expected_hours - (float)\$sum) > 0.001)
    echo 'task#' . \$t->id . ' ' . \$t->name . ': K=' . \$t->expected_hours . ' Σslices=' . \$sum . PHP_EOL;
});

echo '== 2. Assigned containers ==' . PHP_EOL;
App\Models\WorkflowTask::has('subtasks')->whereNotNull('assigned_to')->get(['id','name','assigned_to'])
  ->each(fn(\$t) => print('task#' . \$t->id . ' ' . \$t->name . ' assigned_to=' . \$t->assigned_to . PHP_EOL));

echo '== 3. K drift on live TSR-backed tasks (may be legit overrides) ==' . PHP_EOL;
\$f = app(App\Services\FactorCalculator::class);
App\Models\WorkflowTask::whereIn('status',['locked','open','in_progress'])->whereNotNull('tsr_id')
  ->with('tsr','workflow.project')->get()->each(function (\$t) use (\$f) {
    if (!\$t->tsr || !\$t->workflow?->project) return;
    \$exp = \$f->clientHours((float)\$t->tsr->expect_hours, \$t);
    if (abs(\$exp - (float)\$t->expected_hours) > 0.01)
      echo 'task#' . \$t->id . ' ' . \$t->name . ': stored=' . \$t->expected_hours . ' computed=' . \$exp . PHP_EOL;
});

echo '== 4. Stray hold snapshots ==' . PHP_EOL;
\$heldProjects = App\Models\Project::where('status','hold')->pluck('id');
App\Models\WorkflowTask::whereNotNull('status_before_hold')
  ->whereHas('workflow', fn(\$q) => \$q->whereNotIn('project_id', \$heldProjects))
  ->get(['id','name','status','status_before_hold'])
  ->each(fn(\$t) => print('task#' . \$t->id . ' ' . \$t->name . ' status=' . \$t->status . ' snapshot=' . \$t->status_before_hold . PHP_EOL));
App\Models\Subtask::whereNotNull('status_before_hold')
  ->whereHas('parent.workflow', fn(\$q) => \$q->whereNotIn('project_id', \$heldProjects))
  ->get(['id','name','status','status_before_hold'])
  ->each(fn(\$s) => print('sub#' . \$s->id . ' ' . \$s->name . PHP_EOL));

echo '== 5. Rework lineage ==' . PHP_EOL;
App\Models\WorkflowTask::whereNotNull('reworked_from_id')->get()->each(function (\$t) {
  \$origin = App\Models\WorkflowTask::find(\$t->reworked_from_id);
  if (!\$origin) echo 'task#' . \$t->id . ' orphaned rework (origin gone)' . PHP_EOL;
  elseif (\$origin->reworked_from_id) echo 'task#' . \$t->id . ' rework CHAIN via #' . \$origin->id . PHP_EOL;
});

echo '== 6. queue_order duplicates per assignee ==' . PHP_EOL;
DB::table('workflow_tasks')->whereNotNull('queue_order')->whereNotNull('assigned_to')
  ->select('assigned_to','queue_order',DB::raw('count(*) c'))->groupBy('assigned_to','queue_order')->having('c','>',1)->get()
  ->each(fn(\$r) => print('user#' . \$r->assigned_to . ' queue_order=' . \$r->queue_order . ' ×' . \$r->c . PHP_EOL));

echo '== 7. Duplicate payment labels per project ==' . PHP_EOL;
DB::table('payments')->select('project_id','label',DB::raw('count(*) c'))->groupBy('project_id','label')->having('c','>',1)->get()
  ->each(fn(\$r) => print('project#' . \$r->project_id . ' \"' . \$r->label . '\" ×' . \$r->c . PHP_EOL));

echo '== 8. Received without receiver ==' . PHP_EOL;
App\Models\Payment::whereNotNull('received_at')->whereNull('received_by_user_id')->get(['id','label'])
  ->each(fn(\$p) => print('payment#' . \$p->id . ' ' . \$p->label . PHP_EOL));

echo '== 9. Done without completed_at ==' . PHP_EOL;
App\Models\WorkflowTask::where('status','done')->whereNull('completed_at')->count() . ' tasks' . PHP_EOL;

echo '== 10. employee done without anchor ==' . PHP_EOL;
echo App\Models\WorkflowTask::where('employee_status','done')->whereNull('employee_done_at')->count() . ' tasks, '
   . App\Models\Subtask::where('employee_status','done')->whereNull('employee_done_at')->count() . ' subtasks' . PHP_EOL;
echo '== diagnostics complete ==';"
```

## Repair recipes (run ONLY the ones matching confirmed findings)

All repairs use `saveQuietly()` / targeted helpers, then recompute affected queues ONCE at the end.

```bash
# R1 — re-slice drifted subtasks
php artisan tinker --execute="App\Models\Subtask::rebalanceFor(TASK_ID); echo 'rebalanced';"

# R2 — clear assignee on containers (then recompute the wrongly-charged queue)
php artisan tinker --execute="
\$t = App\Models\WorkflowTask::find(TASK_ID); \$uid = \$t->assigned_to;
\$t->assigned_to = null; \$t->saveQuietly();
if (\$uid) App\Services\TaskScheduler::fromConfig()->recomputeAssigneeQueue(\$uid);
echo 'cleared + recomputed';"

# R3 — K drift: CONFIRM with the user it isn't a manual override first; then
php artisan tinker --execute="
\$t = App\Models\WorkflowTask::with('tsr','workflow.project')->find(TASK_ID);
\$t->expected_hours = app(App\Services\FactorCalculator::class)->clientHours((float)\$t->tsr->expect_hours, \$t);
\$t->saveQuietly();
App\Models\Subtask::rebalanceFor(\$t->id);
if (\$t->assigned_to) App\Services\TaskScheduler::fromConfig()->recomputeAssigneeQueue(\$t->assigned_to);
echo 'K=' . \$t->expected_hours;"

# R4 — drop stray hold snapshots (project not on hold; row not locked)
php artisan tinker --execute="
\$t = App\Models\WorkflowTask::find(TASK_ID);
if (\$t->status === 'locked' && \$t->status_before_hold) { \$t->status = \$t->status_before_hold; }
\$t->status_before_hold = null; \$t->saveQuietly(); echo \$t->status;"

# R6 — renumber a duplicated queue (preserves current order)
php artisan tinker --execute="
\$uid = USER_ID;
\$ids = App\Models\WorkflowTask::where('assigned_to', \$uid)->whereDoesntHave('subtasks')
  ->orderByRaw('COALESCE(queue_order, 2147483647)')->orderBy('assigned_date')->orderBy('id')->pluck('id');
foreach (\$ids as \$i => \$id) DB::table('workflow_tasks')->where('id', \$id)->update(['queue_order' => \$i + 1]);
App\Services\TaskScheduler::fromConfig()->recomputeAssigneeQueue(\$uid);
echo 'renumbered ' . count(\$ids);"

# Global non-destructive schedule refresh (after any batch of repairs)
php artisan schedules:recompute
```

## Rules
- Never `delete()` data in a repair without showing the exact rows and getting a yes. Duplicate payments especially: one may carry a receipt — merge facts, delete the empty one.
- Findings from check 3 are AMBIGUOUS by design (manual K overrides are a feature) — list them, never bulk-fix.
- After repairs, re-run the diagnostic pass and show the before/after.
- On production (`app.skyd.om` / DB `skydv3`), insist on a DB snapshot first.
