# debug-schedule

Debug incorrect P / Q / S / T values on a task or subtask. For deep multi-step investigations, delegate to the `schedule-debugger` agent — this skill is the quick-reference version.

## Columns (exact)
| Col | Field | Stored | Rule |
|-----|-------|--------|------|
| J | `assigned_date` | ✓ | auto-stamped today when assignee set & J null |
| K | `expected_hours` | ✓ | `TSR.expect_hours × priority` (no case/LOD/area) |
| P | `client_expected_finish` | ✓ | J@09:00 + K working hours |
| Q | `actual_expected_finish` | ✓ | chained from prev row's R‖Q, floored at J, + actual hours |
| R | `manual_override_finish` | ✓ | user edit; auto-stamped by `complete()` |
| S | `delay_working_days` | ✓ | workingDaysBetween(P, R‖Q); same-day = 0 |
| T | — | derived live | (R−Q) days × 8 ÷ K; null if no R or method 'Client Meeting' |

## Quick facts that resolve 90% of cases
- **A task that owns subtasks is a container** — it's NOT in the Q chain; debug its subtasks.
- Queue order: `queue_order` (NULLs last) → `assigned_date` → task-before-subtask same date → `id`. Subtasks never have queue_order.
- Settled rows (`done`/`skipped`) anchor the chain at `R ‖ completed_at ‖ Q` but are never rewritten.
- `method='Resp'` → zero hours. `method='Client Meeting'` → T is null.
- Employee leaves only mask in **`recomputeAssigneeQueue`** (per-user calendar) — a single-row `recompute()` ignores leaves.
- Chain start floor: `config('scheduling.evaluation_start')` = 2026-05-01 09:00; Q also never starts before J.
- Weekend = Fri/Sat; holidays cached under `app:holidays:set`.

## One-liner toolkit
```bash
# state dump
php artisan tinker --execute="dump(App\Models\WorkflowTask::with('tsr')->find(ID)->only(['assigned_date','expected_hours','client_expected_finish','actual_expected_finish','manual_override_finish','delay_working_days','queue_order','status']));"

# hours feeding Q
php artisan tinker --execute="\$t=App\Models\WorkflowTask::with('tsr','workflow.project')->find(ID); dump(app(App\Services\FactorCalculator::class)->breakdown(\$t), app(App\Services\FactorCalculator::class)->actualHoursRaw(\$t));"

# full queue recompute (the correct fix for chain/leave issues)
php artisan tinker --execute="App\Services\TaskScheduler::fromConfig()->recomputeAssigneeQueue(USER_ID); echo 'ok';"

# stale holiday cache
php artisan tinker --execute="Cache::forget('app:holidays:set'); echo 'cleared';"

# global non-destructive refresh
php artisan schedules:recompute
```

⚠️ `TaskScheduler::previousAssigneeTask()` is **private** — you can't call it from tinker. To inspect the chain, list and sort the merged queue yourself (the schedule-debugger agent has the ready-made snippet).

## Never
- Hand-write P/Q/S — fix the inputs (J/K/queue_order/calendar) and recompute.
- Loop `save()` over tasks in tinker — each save fires the scheduler hook; use `saveQuietly()` then one `recomputeAssigneeQueue`.
