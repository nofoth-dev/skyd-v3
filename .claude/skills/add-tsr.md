# add-tsr

Add a new TSR (task type) to the catalog — including phase TSRs with subtasks, payment milestones, and reminder cycles.

## TSR fields (what each actually does)

| Field | Effect |
|-------|--------|
| `name` | display name. ⚠️ For `Finance` TSRs, a trailing number 1–100 (e.g. "Won Contract - 33") auto-creates a Payment of contract_value × NN% when a task is created from it |
| `expect_hours` | K baseline AND KPI baseline ("Base line Time(400)") |
| `actual_hours` | firm's real-effort base — Actual h path A (`FactorCalculator::actualBaseHours`). Null → fallback to K. ⚠️ The Tsr.php docblock calls it "informational only" — that comment is stale; it IS read |
| `factor` | KPI multiplier (sheet column H, default 1.0) |
| `method` | behaviour switch, see below |
| `kind` | `'main'` or `'subtask'` |
| `parent_tsr_id` | for `kind='subtask'`: the main TSR this materialises under |
| `order` | catalog ordering (`/tsrs/reorder`) |
| `notification_cycle` | days between coordination reminders while a task from this TSR sits awaiting decision after the engineer finished. Null = no reminders |
| `KPI`, `est_hours` | legacy write-only columns — never read; don't build on them |

## `method` values and their exact effects

| method | Effect |
|--------|--------|
| `Resp` | zero chain hours (Q = start); complexityMultiplier = 1.0 |
| `ops` | complexityMultiplier = 1.0 (LOD/area don't apply); hours still consumed |
| `Client Meeting` | column T (delay-to-task) is null |
| `leave` | KPI is null (Expected h falls back to 8) |
| `Finance` | financial task (accountant notified on open; accountant may close employee_status; name-pct → auto payment) |
| `accounting` | financial task + **auto-assigns the first accountant** on creation |
| anything else | plain engineering work |

(method matching is case-insensitive in code: `strtolower`/`strcasecmp`.)

## Steps

1. **Plain TSR**: add the row via `/tsr-page` (running app) or `database/seeders/TsrSeeder.php` (fresh installs need it there too). No migration for a new row.
2. **Phase with subtasks**: create the main TSR (`kind='main'`), then child rows with `kind='subtask'` + `parent_tsr_id`. When a task is created from the main TSR, `WorkflowTask::created` materialises the subtasks (ordered by name), and **clears any assignee on the parent** — containers are never assigned; the subtasks carry assignment and slices of K.
3. **Eligibility**: empty `tsr_user` pivot = anyone. Add pivot rows to restrict (`eligibleUsers()` relation; enforced by `assertAssigneeEligible` on assignment).
4. **Verify the KPI preview** on `/tsr-page` ("Preview KPI @ area"): `expect_hours × 4 × [1+(area−400)/800] × factor × case`.
5. If the TSR should nag managers for a decision: set `notification_cycle` (days). The `coordination:notify-cycles` command (daily 08:00) anchors on `coordination_notified_at ?? employee_done_at` and recurs every cycle until a decision is made.

## Don't
- Invent a new `method` without wiring it through: `FactorCalculator::complexityMultiplier`, `TaskScheduler` (Resp branch), `WorkflowTask::isFinancialTask`, and the UI method branches in sheet/project-detail.
- Read or extend `tsrs.KPI` / `tsrs.est_hours`.
