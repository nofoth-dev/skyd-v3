# new-feature

Scaffold a complete feature following SkyD v3 conventions. For the individual layers, delegate to the specialist agents: `migration-writer`, `blade-builder`, `role-guard`, `test-writer`; review with `skyd-reviewer`.

## Layer checklist

### 1. Migration + model
- `php artisan make:migration create_x_table` → see migration-writer agent for FK conventions and the column-coupling table.
- Model: explicit `$fillable`, `$casts` for dates/decimals, hooks in `booted()`, **`saveQuietly()` for any save inside a hook**.
- App-level defaults via `$attributes` (like Project does), not DB defaults.

### 2. Controller
- JSON in/out for Alpine: `response()->json($model, 201)` etc.
- Guards FIRST in every mutating action. Reuse `User` gate methods (`canManageProjects`, `canManagePayments`...) or `hasRole('admin', 'pm')`. AuthorizationException → 403; domain rules → `response()->json(['message' => ...], 422)`.
- Validate with `$request->validate([...])`; use `Rule::in([...])` for status-like fields.
- Audit-worthy mutations (money, roles, catalog): `App\Services\ActivityLogger::log($action, $model, $changes, $label)` — it's static; diff helper: `ActivityLogger::diff($original, $updated)`.

### 3. Routes (`routes/web.php`, inside the auth group)
```php
Route::view('/feature-page', 'feature')->name('feature.page');   // page
Route::post('/features', [FeatureController::class, 'store'])->name('features.store');
Route::patch('/features/{feature}', [FeatureController::class, 'update'])->name('features.update');
Route::delete('/features/{feature}', [FeatureController::class, 'destroy'])->name('features.destroy');
```
Scoped resources follow the expenses precedent: `projects/{project}/expenses`.

### 4. View
Copy the closest existing page (clients = simple CRUD, sheet = grid, payments = ledger). Patterns: `x-data="page(@json($rows), {canManage: @json(...)})"`, fetch with `X-CSRF-TOKEN` from the meta tag, `row._saving` flags, refetch-after-save when hooks derive values, `location.reload()` for broad cascades. Details in the blade-builder agent.

### 5. Navigation
Role-gated link in `resources/views/components/layout.blade.php` — sidebar AND mobile drawer.

### 6. Notifications (optional) → `new-notification` skill.

### 7. Tests
Pest; `uses(RefreshDatabase::class)` per file; **no factories except UserFactory** — build scenario helpers with `Model::create` (client model = `use App\Models\client as ClientModel`). See test-writer agent.

### 8. Documentation
Update `CLAUDE.md` (domain model / endpoints / conventions sections) in the same commit.

## Hard rules
- Don't store derived values (Actual h, KPI, VAT net — all computed on read).
- Statuses are strings, not enums; task terminal status is `done` (workflows use `completed`).
- New money fields → frozen-fields list + Alpine recalc parity (see payment-auditor agent).
- New schedule-affecting columns → the hook watch-lists (see cascade-checker agent).
- Roles: 7 exist including `freelancer_lead`; payments mutate = accountant ONLY.
