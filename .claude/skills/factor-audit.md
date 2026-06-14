# factor-audit

Verify the four-rule factor math for a task. For full audits use the `factor-auditor` agent — this is the quick reference.

## The formulas (source-verified)

```
K        = TSR.expect_hours × priority                       (stored; case/LOD/area NEVER apply)
Actual h = TSR.actual_hours × case × priority × LOD × area   (path A, when tsrs.actual_hours > 0)
         = K × case × LOD × area                              (path B fallback)
           → × employee_hours_factor, rounded ONCE by the scheduler
KPI      = TSR.expect_hours × 4 × [1 + (area−400)/800] × TSR.factor × case
           edge: method 'leave' → null · area = -1 → baseline×4 only · area null/0 → drop area term
Expected h (L) = KPI ÷ 4 (fallback 8 when null)
```

**One case table only** (`factors.case`: Normal 1.00 · edit 0.27 · redesign 0.79) — it drives BOTH Actual h and KPI. `factors.kpi` holds only `scale/fallback_hours/area_baseline/area_span`.

## FactorCalculator signatures — scalars!
```php
caseFactor('edit')          priorityFactor('critical')
lodFactor(300)              areaFactor(650)              // interpolates
clientHours(40.0, $task)    actualHours($task)           actualBaseHours($task)
kpiPoint($task)             breakdown($task)             // full factor dump
```

## Quick audit
```bash
php artisan tinker --execute="
\$t = App\Models\WorkflowTask::with('tsr','workflow.project')->find(ID);
\$f = app(App\Services\FactorCalculator::class);
dump([
  'stored K' => (float)\$t->expected_hours,
  'computed K' => \$f->clientHours((float)\$t->tsr->expect_hours, \$t),
  'actual h' => \$f->actualHours(\$t),
  'actual base' => \$f->actualBaseHours(\$t),
  'kpi' => \$f->kpiPoint(\$t),
  'breakdown' => \$f->breakdown(\$t),
]);"
```
A K mismatch is not automatically a bug — an explicitly typed K overrides the auto-calc and is preserved (`updating` hook skips recompute when `expected_hours` is dirty).

## The /rules overlay
- Defaults: `config/factors.php`. Overlay: singleton `factor_settings.payload`, merged by `FactorRegistry::resolved()` (static), cached forever as `app:factors:resolved`, pushed into runtime config at boot.
- `area.lookup`/`lod.lookup` are replaced wholesale by the overlay; scalars merge per key.
- Saving /rules recomputes K for all live TSR-backed tasks + reruns every active queue.
- Inspect: `dump(config('factors'))` · `App\Models\FactorSetting::query()->value('payload')`.
- Reset cache (tests/raw writes): `Cache::forget('app:factors:resolved')`.

## Subtask slices
Parent-owned: `Subtask::rebalanceFor($taskId)` splits parent K in whole cents (largest remainder, Σ exact). Rework subtasks excluded (fixed hours). Direct slice edits are **reverted** by the updating guard.

## Pitfalls
- `caseFactor($task)` → fatal; it takes a string.
- `tsrs.actual_hours` IS used (path A) — the stale comment in Tsr.php says otherwise; trust FactorCalculator.
- `complexityMultiplier` returns 1.0 for methods `ops`/`resp` (case-insensitive) — fixed-effort work ignores LOD/area.
