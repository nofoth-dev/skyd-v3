# add-sheet-column

Add a column to `/sheet` (and usually `/projects-page/{id}`). The sheet renders a MERGED grid: leaf tasks + subtasks + ad-hoc tasks, grouped per engineer.

## Decide the column type first

| Type | Examples | Work needed |
|------|----------|-------------|
| 1. Stored + editable | J, K, R | migration ×2 (tasks + subtasks), model lists, controller validation, yellow cell + `save()` |
| 2. Stored, scheduler-written | P, Q, S | migration ×2, TaskScheduler writes via `saveQuietly`, read-only cell |
| 3. Derived live | T, KPI, Actual h | PHP service method + hydration field + JS mirror — NO storage |

Per project convention, **never store type-3 values**.

## Steps

### A. Schema (types 1–2)
Migration for `workflow_tasks` AND (if applicable) `subtasks`; add to both models' `$fillable`/`$casts`. See the migration-writer agent's column-coupling table.

### B. Cascade wiring (type 1, if it affects P/Q/S)
Add the field to `$scheduleFields` in `WorkflowTask::saved` AND `$watched` in `Subtask::saved`. If it must NOT reschedule (a flag like `coordination_sent`), leave it out deliberately — note that in the migration.

### C. Server hydration
The sheet builds row arrays server-side (`is_subtask`, `is_extra` for ad-hoc, `row_key`, `parent_name`, scheduling fields, factor fields `actual_base`/`client_factor`/`case_factor`/`lod_area_factor`...). Add your field to:
- the task rows query/map in `sheet.blade.php`
- the subtask rows map (or a read-only placeholder)
- the ad-hoc rows map if applicable
- `project-detail.blade.php`'s task + subtask hydration if it shows there too

### D. The grid
- Header `<th>` in position; cell in the row template.
- Editable: yellow-cell pattern → `@change="save(row, 'field', $event.target.value)"`. The sheet's `save()` already routes by row type: `is_subtask` → PATCH `/subtasks/{id}`, `is_extra` → PATCH `/ad-hoc-tasks/{id}`, else `/tasks/{id}`.
- After-save: if hooks/scheduler derive values from your field, follow the existing refetch (GET `/tasks/{id}`) so P/Q/S refresh; case-like fields that spawn cascades use `location.reload()`.
- Subtask read-only fields (J/K/Case are parent-owned): render plain text in the `is_subtask` branch.
- Footer: Σ aggregates sum MAIN rows only (KPI precedent) — decide explicitly for your column.

### E. Controller
`WorkflowTaskController::update` (manager branch) + `SubtaskController::update` + `AdHocTaskController::update` as applicable — validation rule + role gate. Engineers only ever PATCH `employee_status`.

### F. Drag-and-drop
`/tasks/reorder` and the sortable init filter out subtasks (no queue_order). If your column interacts with ordering, keep that filter intact.

## Verify
1. `/sheet` as admin (team view) AND as an engineer (own queue) — both render.
2. Edit → Network tab shows the right endpoint → refresh → persisted.
3. Subtask row behaves (editable or read-only as designed).
4. `php artisan test --filter=ReorderTest` still green.
