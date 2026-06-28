<?php

use App\Models\Project;
use App\Models\TaskCaseRequest;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Services\FactorCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Scaffold: a delivered (done) Normal-case task ready for an engineer to
 * request an edit/redesign on. Returns the moving parts for assertions.
 */
function reworkScenario(array $taskOverrides = []): array
{
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $engineer = User::create(['name' => 'Eng', 'email' => 'eng_' . uniqid() . '@x.test', 'password' => bcrypt('x'), 'role' => 'engineer']);
    $admin    = User::create(['name' => 'Adm', 'email' => 'adm_' . uniqid() . '@x.test', 'password' => bcrypt('x'), 'role' => 'admin']);
    $tsr      = Tsr::create(['name' => 'Arch', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 100, 'factor' => 1.0, 'case' => 'Normal']);

    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Arch', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'assigned_to' => $engineer->id, 'assigned_date' => '2026-05-04', 'status' => 'done',
        ...$taskOverrides,
    ]);

    return compact('client', 'project', 'workflow', 'engineer', 'admin', 'tsr', 'task');
}

test('approving an edit request spawns a new rework task and leaves the original untouched', function () {
    ['task' => $task, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario();

    $originalK      = (float) $task->expected_hours;   // 100 × 1.0 (Normal) × 1.0 (standard)
    $originalStatus = $task->status;
    $before         = WorkflowTask::count();

    $req = TaskCaseRequest::create([
        'task_id' => $task->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'edit', 'reason' => 'client revised the brief', 'status' => 'pending',
    ]);
    $req->approve($admin);

    // Original is NOT mutated.
    $task->refresh();
    expect($task->case)->toBe('Normal')
        ->and($task->status)->toBe($originalStatus)
        ->and((float) $task->expected_hours)->toBe($originalK);

    // A brand-new rework task exists.
    expect(WorkflowTask::count())->toBe($before + 1);

    $rework = WorkflowTask::find($req->fresh()->created_task_id);
    expect($rework)->not->toBeNull()
        ->and($rework->case)->toBe('edit')
        ->and($rework->reworked_from_id)->toBe($task->id)
        ->and($rework->assigned_to)->toBe($engineer->id)
        // A subtask-less (leaf) rework auto-starts like every other opened
        // leaf task — it lands in_progress with started_at stamped, not 'open'.
        ->and($rework->status)->toBe('in_progress')
        ->and($rework->name)->toBe('Arch (edit)')
        // Client h doesn't move with case: 100 × 1.0 (standard) = 100. The edit
        // shows up in Actual h / KPI, not here.
        ->and((float) $rework->expected_hours)->toBe(100.0);

    // Request is recorded + linked to the spawned task.
    expect($req->fresh()->status)->toBe('approved')
        ->and($req->fresh()->created_task_id)->toBe($rework->id);
});

test('rework KPI is added on top of the original (both count)', function () {
    ['task' => $task, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario();
    $f = app(FactorCalculator::class);

    $originalKpi = $f->kpiPoint($task);   // baseline 100 × 4 × area(1) × factor(1) × Normal(1) = 400

    $req = TaskCaseRequest::create([
        'task_id' => $task->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'redesign', 'reason' => 'scope grew', 'status' => 'pending',
    ]);
    $req->approve($admin);
    $task->refresh();

    $rework = WorkflowTask::find($req->fresh()->created_task_id);

    // Original KPI untouched; rework adds its own (baseline × redesign case 0.79).
    expect($f->kpiPoint($task))->toBe($originalKpi)
        ->and($f->kpiPoint($rework))->toBe(round($originalKpi * 0.79, 2));
});

test('reworks page lists approved reworks for admin but is forbidden for engineers', function () {
    ['task' => $task, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario();

    $req = TaskCaseRequest::create([
        'task_id' => $task->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'edit', 'reason' => 'minor tweak', 'status' => 'pending',
    ]);
    $req->approve($admin);

    $this->actingAs($admin)->get('/reworks-page')
        ->assertOk()
        ->assertSee('Arch (edit)');

    $this->actingAs($engineer)->get('/reworks-page')->assertForbidden();
});

test('rework of a TSR-less custom task carries the original K over (case does not reduce it)', function () {
    ['workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario();

    // Hand-built custom task: no TSR, manual K. The creating hook can't derive
    // K, so approve() carries the original's K over unchanged (case doesn't
    // reduce Client h).
    $custom = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Custom', 'tsr_id' => null, 'case' => 'Normal',
        'assigned_to' => $engineer->id, 'assigned_date' => '2026-05-04', 'status' => 'done',
        'expected_hours' => 50,
    ]);

    $req = TaskCaseRequest::create([
        'task_id' => $custom->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'edit', 'reason' => 'small tweak', 'status' => 'pending',
    ]);
    $req->approve($admin);

    $rework = WorkflowTask::find($req->fresh()->created_task_id);
    expect($rework->tsr_id)->toBeNull()
        // K preserved as-is (50), not reduced by the edit case and not lost to null.
        ->and((float) $rework->expected_hours)->toBe(50.0);
});

test('approving a rework on a completed project reopens the project and workflow', function () {
    ['project' => $project, 'workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin, 'tsr' => $tsr]
        = reworkScenario(['status' => 'open']);
    $task = $workflow->tasks()->first();

    // Drive the natural lifecycle to completed/done.
    $task->complete();
    expect($workflow->fresh()->status)->toBe('completed')
        ->and($project->fresh()->status)->toBe('done');

    $req = TaskCaseRequest::create([
        'task_id' => $task->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'redesign', 'reason' => 'client reopened scope', 'status' => 'pending',
    ]);
    $req->approve($admin);

    // Active rework now exists → both reopened so it shows on active boards/KPIs.
    expect($workflow->fresh()->status)->toBe('in_progress')
        ->and($project->fresh()->status)->toBe('in_progress');
});

test('a rework of a rework is rejected', function () {
    ['task' => $task, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario();

    $first = TaskCaseRequest::create([
        'task_id' => $task->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'edit', 'reason' => 'first pass', 'status' => 'pending',
    ]);
    $first->approve($admin);
    $rework = WorkflowTask::find($first->fresh()->created_task_id);

    $second = TaskCaseRequest::create([
        'task_id' => $rework->id, 'requested_by' => $engineer->id,
        'from_case' => 'edit', 'to_case' => 'redesign', 'reason' => 'again', 'status' => 'pending',
    ]);

    expect(fn () => $second->approve($admin))->toThrow(DomainException::class);
});

// ============================================================
// Subtask-level edit/redesign → spawns a rework SUBTASK
// ============================================================
test('approving a subtask edit spawns a rework subtask (full slice; originals untouched)', function () {
    ['workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario(['status' => 'in_progress']);
    $phase = $workflow->tasks()->first(); // K = 100

    $sa = App\Models\Subtask::create(['task_id' => $phase->id, 'name' => 'Sub A', 'order' => 0, 'status' => 'done', 'assigned_to' => $engineer->id]);
    $sb = App\Models\Subtask::create(['task_id' => $phase->id, 'name' => 'Sub B', 'order' => 1, 'status' => 'done', 'assigned_to' => $engineer->id]);
    expect((float) $sa->fresh()->expected_hours)->toBe(50.0); // 100 / 2

    $before = App\Models\Subtask::count();

    $req = TaskCaseRequest::create([
        'task_id' => $phase->id, 'subtask_id' => $sa->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'edit', 'reason' => 'redo this room', 'status' => 'pending',
    ]);
    $req->approve($admin);

    // A rework subtask was added; the two originals keep their 50h slices.
    expect(App\Models\Subtask::count())->toBe($before + 1);
    expect($sa->fresh()->status)->toBe('done')
        ->and((float) $sa->fresh()->expected_hours)->toBe(50.0)
        ->and((float) $sb->fresh()->expected_hours)->toBe(50.0);

    $rework = App\Models\Subtask::find($req->fresh()->created_subtask_id);
    expect($rework)->not->toBeNull()
        ->and($rework->case)->toBe('edit')
        ->and($rework->reworked_from_id)->toBe($sa->id)
        ->and($rework->assigned_to)->toBe($engineer->id)
        ->and($rework->status)->toBe('open')
        ->and($rework->name)->toBe('Sub A (edit)')
        // Client h doesn't move with case — the rework carries the original
        // slice (50). The edit shows in Actual h / KPI, not the billed slice.
        ->and((float) $rework->expected_hours)->toBe(50.0);

    expect($req->fresh()->status)->toBe('approved')
        ->and($req->fresh()->created_subtask_id)->toBe($rework->id);
});

test('approving a subtask rework reopens a done phase', function () {
    ['workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario(['status' => 'done']);
    $phase = $workflow->tasks()->first();
    $sa = App\Models\Subtask::create(['task_id' => $phase->id, 'name' => 'Sub A', 'order' => 0, 'status' => 'done', 'assigned_to' => $engineer->id]);

    $req = TaskCaseRequest::create([
        'task_id' => $phase->id, 'subtask_id' => $sa->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'redesign', 'reason' => 'client reopened this room', 'status' => 'pending',
    ]);
    $req->approve($admin);

    expect($phase->fresh()->status)->toBe('in_progress');
    $rework = App\Models\Subtask::find($req->fresh()->created_subtask_id);
    // 1 sub → full 100h slice (case doesn't reduce Client h).
    expect((float) $rework->expected_hours)->toBe(100.0);
});

test('engineer files a subtask edit request over HTTP; a rework subtask cannot be reworked', function () {
    ['workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario(['status' => 'in_progress']);
    $phase = $workflow->tasks()->first();
    $sa = App\Models\Subtask::create(['task_id' => $phase->id, 'name' => 'Sub A', 'order' => 0, 'status' => 'open', 'assigned_to' => $engineer->id]);

    $this->actingAs($engineer)
        ->postJson("/subtasks/{$sa->id}/case-requests", ['to_case' => 'edit', 'reason' => 'needs a tweak'])
        ->assertCreated();

    $req = TaskCaseRequest::where('subtask_id', $sa->id)->firstOrFail();
    $req->approve($admin);
    $rework = App\Models\Subtask::find($req->fresh()->created_subtask_id);

    // A rework subtask can't itself be reworked (no rework-of-a-rework).
    $this->actingAs($engineer)
        ->postJson("/subtasks/{$rework->id}/case-requests", ['to_case' => 'edit', 'reason' => 'again please'])
        ->assertStatus(422);
});

test('a rework whose TSR has catalog subtasks lands in_progress with open subtasks', function () {
    ['workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin, 'tsr' => $tsr] = reworkScenario();

    // Register a subtask-kind TSR under the main one so the rework materialises a subtask.
    Tsr::create(['name' => 'Sub A', 'kind' => 'subtask', 'parent_tsr_id' => $tsr->id, 'method' => 'waterfall', 'expect_hours' => 10, 'case' => 'Normal']);

    $task = $workflow->tasks()->where('tsr_id', $tsr->id)->first();
    $req = TaskCaseRequest::create([
        'task_id' => $task->id, 'requested_by' => $engineer->id,
        'from_case' => 'Normal', 'to_case' => 'edit', 'reason' => 'redo with subtasks', 'status' => 'pending',
    ]);
    $req->approve($admin);

    $rework = WorkflowTask::with('subtasks')->find($req->fresh()->created_task_id);
    expect($rework->status)->toBe('in_progress')
        ->and($rework->subtasks)->toHaveCount(1)
        ->and($rework->subtasks->first()->status)->toBe('open');
});

// ============================================================
// Admin/PM apply edit/redesign DIRECTLY (no request, no approval step)
// ============================================================
test('admin reworks a task directly via /tasks/{id}/rework → new task + shows on reworks-page', function () {
    ['task' => $task, 'admin' => $admin] = reworkScenario();
    $before = WorkflowTask::count();

    $this->actingAs($admin)
        ->postJson("/tasks/{$task->id}/rework", ['to_case' => 'edit'])
        ->assertCreated();

    expect(WorkflowTask::count())->toBe($before + 1);
    $rework = WorkflowTask::where('reworked_from_id', $task->id)->first();
    expect($rework)->not->toBeNull()
        ->and($rework->case)->toBe('edit')
        ->and($rework->name)->toBe('Arch (edit)')
        // Client h unchanged by case: 100 × 1.0 (standard) = 100.
        ->and((float) $rework->expected_hours)->toBe(100.0);

    // The rework is auditable on /reworks-page.
    $this->actingAs($admin)->get('/reworks-page')->assertOk()->assertSee('Arch (edit)');
});

test('admin reworks a subtask directly via /subtasks/{id}/rework → new subtask, full slice', function () {
    ['workflow' => $workflow, 'engineer' => $engineer, 'admin' => $admin] = reworkScenario(['status' => 'in_progress']);
    $phase = $workflow->tasks()->first();
    $sa = App\Models\Subtask::create(['task_id' => $phase->id, 'name' => 'Sub A', 'order' => 0, 'status' => 'open', 'assigned_to' => $engineer->id]);
    $before = App\Models\Subtask::count();

    $this->actingAs($admin)
        ->postJson("/subtasks/{$sa->id}/rework", ['to_case' => 'redesign'])
        ->assertCreated();

    expect(App\Models\Subtask::count())->toBe($before + 1);
    $rework = App\Models\Subtask::where('reworked_from_id', $sa->id)->first();
    expect($rework)->not->toBeNull()
        ->and($rework->case)->toBe('redesign')
        // Client h (the slice) doesn't move with case.
        ->and((float) $rework->expected_hours)->toBe((float) $sa->fresh()->expected_hours);
});

test('non-managers cannot rework directly', function () {
    ['task' => $task, 'engineer' => $engineer] = reworkScenario();
    $this->actingAs($engineer)
        ->postJson("/tasks/{$task->id}/rework", ['to_case' => 'edit'])
        ->assertForbidden();
});
