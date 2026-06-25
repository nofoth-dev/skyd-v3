<?php

use App\Http\Controllers\AdHocTaskController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\CoordinationController;
use App\Http\Controllers\EmployeeLeaveController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReworkController;
use App\Http\Controllers\StartAssignmentController;
use App\Http\Controllers\RulesController;
use App\Http\Controllers\TsrController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SubtaskController;
use App\Http\Controllers\TaskCaseRequestController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkflowController;
use App\Http\Controllers\WorkflowTaskController;
use App\Http\Controllers\WorkflowTemplateController;
use Illuminate\Support\Facades\Route;

// Guest
Route::middleware('guest')->group(function () {
    Route::get('/login',  [AuthController::class, 'showLogin'])->name('login');
    // Throttle: 5 attempts per minute per IP. Small enough to defeat brute
    // force (we have ~10 known users) while not blocking real typos.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
});

Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

// Authenticated app
Route::middleware(['auth', \App\Http\Middleware\EnsureNotBlocked::class])->group(function () {
    Route::view('/',              'dashboard')->name('dashboard');
    Route::view('/crm',           'crm')->name('crm');
    Route::view('/sheet',         'sheet')->name('sheet');
    Route::view('/projects-page', 'projects')->name('projects.page');
    Route::get('/projects-page/{project}', function (\App\Models\Project $project) {
        return view('project-detail', ['project' => $project]);
    })->name('projects.detail');
    Route::view('/clients-page',  'clients')->name('clients.page');
    Route::view('/tsr-page',      'tsr')->name('tsr.page');
    Route::view('/templates',     'templates')->name('templates.page');
    Route::view('/approvals',     'approvals')->name('approvals.page');
    Route::view('/employees',     'employees')->name('employees.page');
    Route::view('/payments-page', 'payments')->name('payments.page');
    Route::view('/payments-page/aging', 'payments-aging')->name('payments.aging');
    Route::view('/extras',        'extras')->name('extras.page');
    Route::get('/reports',         [ReportController::class, 'index'])->name('reports.page');
    Route::get('/reworks-page',    [ReworkController::class, 'index'])->name('reworks.page');
    // Coordination board — admin/PM cross-project follow-up of the open task +
    // next task per project (CoordinationController guards the role).
    Route::get('/coordination',    [CoordinationController::class, 'index'])->name('coordination.page');

    // Holidays — admin-only firm-wide off-day catalog. Mutations recompute
    // every active engineer queue so existing tasks pick up the new mask
    // immediately (no stale P/Q until the next save event).
    Route::get('/holidays-page',         [HolidayController::class, 'page'])->name('holidays.page');
    Route::get('/holidays',              [HolidayController::class, 'index'])->name('holidays.index');
    Route::post('/holidays',             [HolidayController::class, 'store'])->name('holidays.store');
    Route::delete('/holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');

    // Rules — admin-only editor for the four-rule factor model + KPI params.
    // Saving overlays config/factors.php and recomputes K + reschedules every
    // active queue so the new factors take effect across all tasks at once.
    Route::get('/rules',   [RulesController::class, 'page'])->name('rules.page');
    Route::patch('/rules', [RulesController::class, 'update'])->name('rules.update');

    // Per-employee leaves — admin + PM. Stored separately from holidays so the
    // scheduler can layer them onto a single engineer's calendar without
    // affecting anyone else's chain.
    Route::post('/employee-leaves',         [EmployeeLeaveController::class, 'store'])->name('employee-leaves.store');
    Route::delete('/employee-leaves/{leave}', [EmployeeLeaveController::class, 'destroy'])->name('employee-leaves.destroy');

    // Admin: employee management
    Route::get('/users',                       [UserController::class, 'index'])->name('users.index');
    Route::post('/users',                      [UserController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}',              [UserController::class, 'update'])->name('users.update');
    Route::post('/users/{user}/password',      [UserController::class, 'resetPassword'])->name('users.password');
    Route::delete('/users/{user}',             [UserController::class, 'destroy'])->name('users.destroy');

    // Admin/PM apply edit/redesign directly → spawn a rework (no request flow).
    Route::post('/tasks/{task}/rework',       [TaskCaseRequestController::class, 'reworkTask'])->name('tasks.rework');
    Route::post('/subtasks/{subtask}/rework', [TaskCaseRequestController::class, 'reworkSubtask'])->name('subtasks.rework');

    // Case-change request flow
    Route::post('/tasks/{task}/case-requests', [TaskCaseRequestController::class, 'store'])->name('case-requests.store');
    Route::get('/case-requests',                       [TaskCaseRequestController::class, 'index'])->name('case-requests.index');
    Route::post('/case-requests/{caseRequest}/approve',[TaskCaseRequestController::class, 'approve'])->name('case-requests.approve');
    Route::post('/case-requests/{caseRequest}/reject', [TaskCaseRequestController::class, 'reject'])->name('case-requests.reject');
    Route::patch('/case-requests/{caseRequest}/note',  [TaskCaseRequestController::class, 'updateNote'])->name('case-requests.note');
    Route::delete('/case-requests/{caseRequest}',      [TaskCaseRequestController::class, 'destroy'])->name('case-requests.destroy');

    // Notifications
    Route::get('/notifications',              [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{id}/read',   [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all',    [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::delete('/notifications/clear-read',[NotificationController::class, 'clearRead'])->name('notifications.clear-read');
    Route::delete('/notifications/clear-all', [NotificationController::class, 'clearAll'])->name('notifications.clear-all');
    Route::delete('/notifications/{id}',      [NotificationController::class, 'destroy'])->name('notifications.destroy');

    Route::apiResource('projects', ProjectController::class);
    Route::get('projects/{project}/start-units', [StartAssignmentController::class, 'units'])->name('projects.start-units');
    Route::apiResource('clients',  ClientController::class);
    Route::post('clients/{client}/convert', [ClientController::class, 'convert'])->name('clients.convert');
    Route::post('/tsrs/reorder',   [TsrController::class, 'reorder'])->name('tsrs.reorder');
    Route::apiResource('tsrs',     TsrController::class);
    Route::apiResource('ad-hoc-tasks', AdHocTaskController::class)->parameters(['ad-hoc-tasks' => 'adHocTask']);

    // Payments — accountant-managed project payment ledger.
    Route::get('payments',            [PaymentController::class, 'index'])->name('payments.index');
    Route::post('payments',           [PaymentController::class, 'store'])->name('payments.store');
    Route::patch('payments/{payment}', [PaymentController::class, 'update'])->name('payments.update');
    Route::delete('payments/{payment}',[PaymentController::class, 'destroy'])->name('payments.destroy');
    Route::post('payments/{payment}/mark-received', [PaymentController::class, 'markReceived'])->name('payments.mark-received');
    // Phase 4 — adjustments on top of a frozen payment row.
    Route::post('payments/{payment}/adjustments',  [PaymentController::class, 'storeAdjustment'])->name('payments.adjustments.store');
    Route::delete('payment-adjustments/{adjustment}', [PaymentController::class, 'destroyAdjustment'])->name('payment-adjustments.destroy');
    // Phase 3 UI — audit-log timeline for a single payment row.
    Route::get('payments/{payment}/history', [PaymentController::class, 'history'])->name('payments.history');

    // Expenses — project-tied money OUT. Read by admin/PM/accountant; only
    // accountant writes. Routes are scoped under {project} so ExpenseController
    // can guard cross-project access without an extra query.
    Route::get('projects/{project}/expenses',                  [ExpenseController::class, 'index'])->name('projects.expenses.index');
    Route::post('projects/{project}/expenses',                 [ExpenseController::class, 'store'])->name('projects.expenses.store');
    Route::patch('projects/{project}/expenses/{expense}',      [ExpenseController::class, 'update'])->name('projects.expenses.update');
    Route::delete('projects/{project}/expenses/{expense}',     [ExpenseController::class, 'destroy'])->name('projects.expenses.destroy');

    Route::apiResource('workflow-templates', WorkflowTemplateController::class)
        ->parameters(['workflow-templates' => 'template']);
    Route::post('workflow-templates/{template}/tasks',  [WorkflowTemplateController::class, 'storeTask'])->name('workflow-templates.tasks.store');
    Route::patch('workflow-template-tasks/{task}',      [WorkflowTemplateController::class, 'updateTask'])->name('workflow-template-tasks.update');
    Route::delete('workflow-template-tasks/{task}',     [WorkflowTemplateController::class, 'destroyTask'])->name('workflow-template-tasks.destroy');
    Route::put('workflow-template-tasks/{task}/prerequisites', [WorkflowTemplateController::class, 'syncTaskPrerequisites'])->name('workflow-template-tasks.prerequisites');
    Route::post('projects/{project}/apply-template',    [WorkflowTemplateController::class, 'applyToProject'])->name('projects.apply-template');

    Route::apiResource('workflows', WorkflowController::class)->except(['index']);
    Route::post('workflows/{workflow}/start', [WorkflowController::class, 'start'])
        ->name('workflows.start');
    Route::post('workflows/{workflow}/sync-template', [WorkflowController::class, 'syncTemplate'])
        ->name('workflows.sync-template');
    Route::post('workflows/{workflow}/tasks', [WorkflowTaskController::class, 'store'])
        ->name('workflows.tasks.store');

    Route::prefix('tasks')->name('tasks.')->group(function () {
        Route::post('reorder',              [WorkflowTaskController::class, 'reorder'])->name('reorder');
        Route::get('{task}',                [WorkflowTaskController::class, 'show'])->name('show');
        Route::patch('{task}',              [WorkflowTaskController::class, 'update'])->name('update');
        Route::delete('{task}',             [WorkflowTaskController::class, 'destroy'])->name('destroy');
        Route::post('{task}/start',         [WorkflowTaskController::class, 'start'])->name('start');
        Route::post('{task}/complete',      [WorkflowTaskController::class, 'complete'])->name('complete');
        Route::post('{task}/skip',          [WorkflowTaskController::class, 'skip'])->name('skip');
        Route::post('{task}/unskip',        [WorkflowTaskController::class, 'unskip'])->name('unskip');
        Route::put('{task}/prerequisites',  [WorkflowTaskController::class, 'syncPrerequisites'])->name('prerequisites');
        Route::post('{task}/subtasks',      [SubtaskController::class, 'store'])->name('subtasks.store');
    });

    Route::prefix('subtasks')->name('subtasks.')->group(function () {
        Route::patch('{subtask}',          [SubtaskController::class, 'update'])->name('update');
        Route::delete('{subtask}',         [SubtaskController::class, 'destroy'])->name('destroy');
        Route::post('{subtask}/complete',  [SubtaskController::class, 'complete'])->name('complete');
        Route::post('{subtask}/skip',      [SubtaskController::class, 'skip'])->name('skip');
        Route::post('{subtask}/unskip',    [SubtaskController::class, 'unskip'])->name('unskip');
        Route::post('{subtask}/case-requests', [TaskCaseRequestController::class, 'storeForSubtask'])->name('case-requests.store');
    });
});
