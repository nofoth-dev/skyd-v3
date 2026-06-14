# add-factor-group

Add a new factor group (a fifth rule) or a new runtime-editable parameter to the hour model. This is the "all three places" task CLAUDE.md warns about — config default, registry merge semantics, rules UI — plus the calculator and the cascade.

## The five integration points

### 1. `config/factors.php` — the immutable default
```php
'myfactor' => [
    'baseline' => X,
    'lookup'   => [ ... ],   // only if it's a curve like area/lod
    // or scalar keys like case/priority
],
```
Document the formula in the file's header comment (it's the spec of record).

### 2. `FactorRegistry::merge()` — overlay semantics
Decide: is your group a **curve** (admin must be able to DELETE breakpoints → the lookup must be replaced wholesale, like `area.lookup`/`lod.lookup`) or **scalars** (per-key merge is fine, like case/priority)? The current `merge()` replaces any supplied key as-is per group — verify your shape survives a round-trip:
```bash
php artisan tinker --execute="
dump(App\Services\FactorRegistry::merge(
  App\Services\FactorRegistry::defaults(),
  ['myfactor' => ['lookup' => [100 => 1.0]]]
)['myfactor']);"
```
(If `merge` is private, test via `resolved()` after writing a FactorSetting.)

### 3. `FactorCalculator` — the math
- Scalar group: a `myFactor(string $key): float` reading `config('factors.myfactor.X')`.
- Curve: follow `areaFactor` (exact lookup → `interpolate`, clamped at ends).
- Wire it into the right product — and ONLY the right one:
  - Client-billed K? (almost never — K = base × priority by firm decision)
  - Actual h (`actualHoursRaw` — remember both path A and path B)
  - KPI (`kpiPoint` — mind the area sentinels)
- Add it to `breakdown()` so the auditors see it.

### 4. `/rules` — RulesController + rules.blade.php
- `page()`: include the group (curves go through `lookupToList` for the Alpine `[{key, value}]` shape).
- `update()` validation: scalars `numeric|min:0|max:10`-style; curves `array|min:2` of `{key: int ≥ 0, value: numeric 0–20}` (mirror the area/lod rules).
- The form section in `rules.blade.php` (copy the closest group's markup).
- `recomputeEverything()` already covers the cascade IF your factor feeds K or Q: pass 1 rewrites K on live TSR-backed tasks (triggering subtask rebalance via hooks), pass 2 reruns every active queue. If your factor feeds something else (e.g. only KPI), no recompute is needed — KPI is derived live.

### 5. The JS mirrors
If the factor changes Actual h, the sheet and project-detail compute it client-side from hydrated fields (`actual_base`, `client_factor`, `case_factor`, `lod_area_factor`). Add your factor to the hydrated row payload AND both JS formulas, or displayed Actual h will diverge from the Q chain.

## Where the factor's INPUT lives
Decide the source field: project-level (like lod/area/priority → add to projects + ProjectController validation + `recomputeAfterFactorChange`'s `$changedKeys` handling) or task-level (like case → task column + the K-recompute branch in `WorkflowTask::updating`).

## Tests (factor-calculator suite precedent)
```php
test('myfactor: X = Y', function () {
    expect(app(App\Services\FactorCalculator::class)->myFactor('X'))->toBe(Y);
});
```
Plus: a CascadeTest-style assertion that changing the input recomputes what it should (and does NOT touch K if it shouldn't), and a rules round-trip (PATCH /rules → assert overlay applied + K/queues recomputed). Remember `Cache::forget(App\Models\FactorSetting::CACHE_KEY)` in test setup.

## Review
Run the `skyd-reviewer` agent on the diff — invariants I1 (hour model) and I6 (cache) cover exactly this change class.
