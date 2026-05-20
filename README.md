# SkyD v3

Project console for a multi-disciplinary engineering firm. Turns the team's master Google Sheet (TSR catalogue, per-engineer task queues, NETWORKDAYS-based delay tracking) into a multi-user web app that anyone in the firm — admin, PM, finance, BD, engineer — can use directly.

Built with **Laravel 12 + Blade + Alpine.js + Tailwind 4 + MySQL**.

---

## What it does

- **Per-engineer queues** — every engineer sees a "My Queue" spreadsheet of every task assigned to them, with the same J / K / P / Q / R / S / T columns as the original sheet.
- **Team queue** — admin/PM see one queue per employee, side by side, with drag-and-drop reordering that recomputes every downstream date in real time.
- **Project workflow** — each project has a workflow built from a TSR (task type) catalogue, optionally seeded from a workflow template. Tasks gate on a prerequisite DAG; phases auto-open subtasks.
- **Two-stage hour model** — client-promised hours (`K`) and engineer-actual hours (`Q` chain) are computed separately so case/priority changes don't leak project complexity to the client side, and vice versa.
- **Case-change requests** — engineers can request a task be re-scoped (edit / redesign); admin or PM approves on `/approvals`.
- **Delay tracking** — column **S** (delay to client) as percentage of working days, column **T** (delay to task) as ratio of task length. Both live-recompute when J / K / R / queue order change.
- **Notifications** — task-opened, subtask-opened, case-request created / decided. Surfaced via the bell in the top bar.
- **Working-hours calendar** — replaces `NETWORKDAYS.INTL("0000110")` and friends. Configurable workday window and weekend mask (defaults to Sun–Thu working week, Fri+Sat weekend — Omani schedule).

---

## The four-rule hour model

Defined in [`config/factors.php`](config/factors.php), applied by [`app/Services/FactorCalculator.php`](app/Services/FactorCalculator.php).

| Rule | Affects | Source | Values |
|------|---------|--------|--------|
| **R1 Case**      | Task time   | `workflow_tasks.case` | Normal 1.00 · edit 0.27 · redesign 0.79 |
| **R2 Area**      | Task time   | `projects.area`       | 400 → 1.00 · 600 → 1.31 · 800 → 1.51 (linear interp) |
| **R3 LOD**       | Task time   | `projects.lod`        | 200 → 0.84 · 300 → 1.00 · 400 → 1.15 |
| **R4 Priority**  | Deadline    | `projects.priority` (cascades from `clients.priority`) | standard 1.00 · priority 0.80 · critical 0.65 |

```
K  (client hours, stored)    =  TSR.expect_hours × case × priority
Actual h (derived live)      =  K × LOD × area × employee_hours_factor
                             =  TSR × case × priority × LOD × area × employee_factor
```

- Column **K · Client h** = what the client was quoted. LOD and area never touch it.
- Column **Actual h**     = the engineer's real workload. Recomputed live on the sheet and project pages.
- Column **P · Client expec.** = `J + K` working hours.
- Column **Q · Expected**      = chained across the assignee's queue, using actual h.

---

## Sheet columns (mirror the master Google Sheet)

| Col | Field | What it represents |
|-----|-------|--------------------|
| J | `assigned_date` | Date this task entered the queue (editable) |
| K | `expected_hours` | Client-promised hours — TSR × case × priority |
| P | `client_expected_finish` | Client-quoted finish = J + K working hours |
| Q | `actual_expected_finish` | Chained per-employee finish = previous task's (R or Q) + actual h |
| R | `manual_override_finish` | Real delivery datetime, set when the engineer ships |
| S | `delay_working_days` | NETWORKDAYS(P, R \|\| Q) − 1, rendered as % (1 day = 100%) |
| T | derived live | (R − Q) × hoursPerDay ÷ K — null when R empty or method = "Client Meeting" |

Yellow-tinted cells (J · K · R) are editable inline. P / Q / S / T recompute server-side on every save.

---

## Roles

- **admin** — full control, employee management, drag-and-drop reorder of any queue.
- **pm** — workflow management, queue reorder, case-request approvals.
- **business developer / finance** — can pick the engineer for a task; can view all queues.
- **engineer** — owns one queue; sees only their tasks; requests scope changes via `/approvals` flow.

Users can hold a primary + extra roles (`user_roles` table). `User::hasRole('admin', 'pm', …)` is the only role check used throughout.

---

## Getting started

### Prerequisites
- **PHP 8.4+** (Composer enforces this)
- **MySQL 8** (or compatible)
- **Node 18+** for Vite / Tailwind 4
- **Composer 2**

### Install

```bash
git clone <repo> skydv3
cd skydv3

composer install
npm install

cp .env.example .env             # then edit DB credentials
php artisan key:generate

php artisan migrate --seed       # creates schema + sample data
```

### Run

```bash
# Terminal 1 — Laravel
php artisan serve                # http://localhost:8000

# Terminal 2 — Vite dev server
npm run dev
```

The seeders create one admin, sample clients, a TSR catalogue, workflow templates, and a starter project. Log in with the admin email/password printed by `UserSeeder`.

### Production build

```bash
npm run build
php artisan migrate --force
php artisan config:cache route:cache view:cache
```

---

## Repository layout

```
app/
  Http/Controllers/      Auth, Project, Client, TSR, Workflow, WorkflowTask, Subtask,
                         TaskCaseRequest, Notification, User, WorkflowTemplate
  Models/                client, Project, Workflow, WorkflowTask, Subtask, Tsr,
                         User, UserRole, TaskCaseRequest, WorkflowTemplate, …
  Notifications/         TaskOpened, SubtaskOpened, CaseRequestCreated, CaseRequestDecided
  Services/
    FactorCalculator.php   Single source of truth for R1-R4 math.
    TaskScheduler.php      Computes P, Q, S, T; chains queues.
    WorkingHoursCalendar.php  Replaces NETWORKDAYS / addWorkingHours.

config/
  factors.php            R1-R4 multipliers (edit here to retune the firm's model)
  scheduling.php         Working hours, weekend mask, evaluation start

database/
  migrations/            23 migrations — full schema history
  seeders/               Sample data (UserSeeder is the entry point)

resources/views/
  sheet.blade.php          /sheet — the queue (admin = all employees)
  project-detail.blade.php /projects-page/{id} — workflow + diagram + subtasks
  crm.blade.php            Lightweight CRM (clients × projects)
  approvals.blade.php      Case-change request queue
  templates.blade.php      Workflow template builder
  tsr.blade.php            TSR catalogue + eligibility editor
  employees.blade.php      User management (admin only)
  components/              layout, page-hero
```

---

## Common operations

### Edit the factor multipliers

Just edit [`config/factors.php`](config/factors.php). To re-cost existing tasks after a change:

```bash
php artisan tinker
>>> App\Models\Project::all()->each->recomputeAfterFactorChange(['priority','lod','area']);
```

### Change the working week

Edit [`config/scheduling.php`](config/scheduling.php):

```php
'workday_start_hour' => 9,
'workday_end_hour'   => 17,
'weekend_days'       => [5, 6],    // Carbon: 0=Sun … 6=Sat
```

### Cascade a client priority change to all their projects

Already automatic — `ClientController::update` writes `priority` to every project under the client and triggers a re-schedule.

### Reorder an engineer's queue

Admin/PM only. On `/sheet`, drag a row by its handle (left margin). The endpoint is `POST /tasks/reorder` and accepts `{ assignee_id, task_ids[] }`.

### Read the AI agent docs

The internal architecture summary aimed at Claude / AI agents lives in [`CLAUDE.md`](CLAUDE.md). Useful as a quick reference for anyone, not just AI.

---

## Tech notes

- **No SPA** — server-rendered Blade. Alpine handles only local UI state and `fetch` calls. Vite bundles CSS/JS.
- **No queue worker required** — notifications use the `database` channel; the bell polls `/notifications` every 30 s.
- **DB events drive the schedule** — `WorkflowTask::saved` triggers `TaskScheduler::recompute()` whenever a schedule field changes. `saveQuietly` inside the scheduler prevents recursion.
- **Subtasks are sliced** — when a parent task's K changes, `Subtask::rebalanceFor` redistributes the hours equally across child subtasks.
- **Working-hours math** — `WorkingHoursCalendar::addWorkingHours`, `workingDaysBetween`, `snap`. These replace the spreadsheet's `=NETWORKDAYS.INTL(...,"0000110")` literals.

---

## Routes (high level)

```
GET    /                            dashboard
GET    /sheet                       per-engineer (or team) queue
GET    /projects-page/{project}     workflow + tasks + subtasks
GET    /crm  /clients-page  /tsr-page  /templates  /approvals  /employees

apiResource projects | clients | tsrs | workflow-templates
apiResource workflows (no index)

POST   /tasks/reorder               admin/PM — drag-and-drop reorder
PATCH  /tasks/{task}                full update (admin/PM) or own employee_status (engineer)
POST   /tasks/{task}/start          admin/PM
POST   /tasks/{task}/complete       admin/PM
POST   /tasks/{task}/case-requests  engineer request flow
POST   /case-requests/{id}/approve  admin/PM
POST   /case-requests/{id}/reject   admin/PM

POST   /tasks/{task}/subtasks       create subtask (admin/PM)
PATCH  /subtasks/{subtask}          update (admin/PM/assignee)
POST   /subtasks/{subtask}/complete

GET    /notifications
POST   /notifications/{id}/read
POST   /notifications/read-all
```

---

## License

Internal project. © Nafous Engineering Consultancy.

Built on top of the [Laravel framework](https://laravel.com) (MIT).
