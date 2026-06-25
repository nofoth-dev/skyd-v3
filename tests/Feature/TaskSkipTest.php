<?php

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Per-project "disable a task" (skip). admin/PM mark a task `skipped` so it
 * drops out of THIS project's flow without touching the source template; the
 * cascade then opens whatever comes after it. Reversible via unskip.
 */
function skipAdmin(): User
{
    return User::create(['name' => 'A', 'email' => 'adm_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'admin']);
}

function skipEngineer(): User
{
    return User::create(['name' => 'E', 'email' => 'eng_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
}

/** A project + live workflow of N sequential leaf tasks (T1..TN), all owned by one engineer. */
function sequentialWorkflow(int $count = 4): array
{
    $eng     = skipEngineer();
    $client  = ClientModel::create(['name' => 'C']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);

    $tasks = [];
    for ($i = 1; $i <= $count; $i++) {
        $tsr = Tsr::create([
            'name' => "T{$i}", 'kind' => 'main', 'method' => 'waterfall',
            'expect_hours' => 8, 'case' => 'Normal',
        ]);
        $tasks[$i] = WorkflowTask::create([
            'workflow_id' => $workflow->id, 'name' => "T{$i}", 'status' => 'locked',
            'tsr_id' => $tsr->id, 'case' => 'Normal', 'order' => $i,
            'assigned_to' => $eng->id, 'assigned_date' => '2026-05-0' . $i,
        ]);
    }

    $workflow->start();

    // Return FRESH instances keyed by order. The creation-time instances cache
    // a workflow.project relation from when the project was momentarily `hold`
    // (the saving-hook snap before the workflow existed) — complete() would
    // then read a stale hold status. Route-model binding never hits this; the
    // reload keeps the test faithful to production.
    $tasks = $workflow->tasks()->orderBy('order')->get()->keyBy('order')->all();

    return compact('eng', 'client', 'project', 'workflow', 'tasks');
}

function isActive(WorkflowTask $t): bool
{
    return in_array($t->fresh()->status, ['open', 'in_progress'], true);
}

test('skipping the current task opens the one after it', function () {
    $s = sequentialWorkflow(3);
    [$t1, $t2, $t3] = [$s['tasks'][1], $s['tasks'][2], $s['tasks'][3]];

    expect(isActive($t1))->toBeTrue();              // first task auto-started
    $t1->complete();
    expect(isActive($t2))->toBeTrue();              // T2 is now the current task
    expect($t3->fresh()->status)->toBe('locked');

    $t2->skip();                                    // disable the current task

    expect($t2->fresh()->status)->toBe('skipped');
    expect(isActive($t3))->toBeTrue();              // flow advanced to T3
});

test('skipping a FUTURE locked task does NOT open downstream prematurely', function () {
    $s = sequentialWorkflow(3);
    [$t1, $t2, $t3] = [$s['tasks'][1], $s['tasks'][2], $s['tasks'][3]];

    // T1 is in progress; T2 and T3 are locked. Disable the future task T2.
    $t2->skip();

    expect($t2->fresh()->status)->toBe('skipped');
    // T3 must stay locked — its real predecessor (T1) isn't done yet.
    expect($t3->fresh()->status)->toBe('locked');
    expect(isActive($t1))->toBeTrue();

    // When T1 finishes, the flow jumps THROUGH the disabled T2 to T3.
    $t1->complete();
    expect(isActive($t3))->toBeTrue();
});

test('DAG: skipping a prerequisite does NOT open its dependent until the real work above is approved', function () {
    // Template-wired workflows use explicit prerequisites (a DAG), not the
    // sequential fallback. T1<-T2<-T3<-T4<-T5. With T3 still in progress,
    // disabling T4 must NOT open T5 — T5 now waits on T3 (T4's own prereq).
    $s = sequentialWorkflow(5);
    $t = $s['tasks'];
    for ($i = 2; $i <= 5; $i++) {
        $t[$i]->prerequisites()->attach($t[$i - 1]->id);
    }

    $t[1]->fresh()->complete();
    $t[2]->fresh()->complete();          // T3 is now the current (in_progress) task
    expect($t[3]->fresh()->status)->toBe('in_progress');

    $t[4]->fresh()->skip();              // disable the future prerequisite T4

    expect($t[4]->fresh()->status)->toBe('skipped');
    expect($t[5]->fresh()->status)->toBe('locked'); // <- the bug: must stay locked

    $t[3]->fresh()->complete();          // admin/PM approve the remaining task above
    expect(isActive($t[5]))->toBeTrue(); // only NOW does T5 open, jumping over T4
});

test('disabling is reversible — unskip puts the task back in the flow', function () {
    $s = sequentialWorkflow(3);
    [$t1, $t2, $t3] = [$s['tasks'][1], $s['tasks'][2], $s['tasks'][3]];

    $t1->complete();             // T2 current
    $t2->skip();                 // disable T2 → T3 opens
    expect(isActive($t3))->toBeTrue();

    $t2->unskip();               // re-enable T2
    // T2's predecessor (T1) is done, so re-enabling opens it again.
    expect($t2->fresh()->status)->not->toBe('skipped');
    expect(isActive($t2))->toBeTrue();
});

test('skipping a phase disables its subtasks too', function () {
    $eng     = skipEngineer();
    $client  = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);

    // A parent TSR with one subtask-kind child → the phase materialises a subtask.
    $parentTsr = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    Tsr::create(['name' => 'Sub', 'kind' => 'subtask', 'parent_tsr_id' => $parentTsr->id, 'method' => 'waterfall', 'expect_hours' => 4, 'case' => 'Normal']);

    $phase = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'Phase', 'status' => 'locked', 'tsr_id' => $parentTsr->id, 'case' => 'Normal', 'order' => 1]);
    $next  = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'After', 'status' => 'locked', 'tsr_id' => Tsr::create(['name' => 'After', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal'])->id, 'case' => 'Normal', 'order' => 2, 'assigned_to' => $eng->id]);
    $workflow->start();

    expect($phase->subtasks()->count())->toBeGreaterThan(0);

    $phase->skip();

    expect($phase->fresh()->status)->toBe('skipped');
    expect(Subtask::where('task_id', $phase->id)->where('status', '!=', 'skipped')->count())->toBe(0);
    expect(isActive($next))->toBeTrue(); // flow advanced past the disabled phase
});

test('the source template is never touched by a skip', function () {
    $tsr = Tsr::create(['name' => 'TplTask', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $tpl = WorkflowTemplate::create(['name' => 'Gold']);
    WorkflowTemplateTask::create(['template_id' => $tpl->id, 'tsr_id' => $tsr->id, 'name' => 'TplTask', 'order' => 1]);

    $tplTaskBefore = WorkflowTemplateTask::where('template_id', $tpl->id)->get()->toArray();

    $s = sequentialWorkflow(2);
    $s['tasks'][1]->skip();

    // Template tasks are an entirely separate table — unchanged, none deleted.
    expect(WorkflowTemplateTask::where('template_id', $tpl->id)->get()->toArray())->toBe($tplTaskBefore);
    // The skipped task still exists on the workflow (disabled, not deleted).
    expect(WorkflowTask::find($s['tasks'][1]->id)->status)->toBe('skipped');
});

/** A live phase that owns $n subtasks (+ a following task), all under one engineer. */
function phaseWithSubtasks(int $n = 2): array
{
    $eng     = skipEngineer();
    $client  = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);

    $parentTsr = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    for ($i = 1; $i <= $n; $i++) {
        Tsr::create(['name' => "Sub{$i}", 'kind' => 'subtask', 'parent_tsr_id' => $parentTsr->id, 'method' => 'waterfall', 'expect_hours' => 4, 'case' => 'Normal']);
    }
    $phase = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'Phase', 'status' => 'locked', 'tsr_id' => $parentTsr->id, 'case' => 'Normal', 'order' => 1]);
    $next  = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'After', 'status' => 'locked', 'tsr_id' => Tsr::create(['name' => 'After', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal'])->id, 'case' => 'Normal', 'order' => 2, 'assigned_to' => $eng->id]);
    $workflow->start();

    $subs = Subtask::where('task_id', $phase->id)->orderBy('id')->get();
    foreach ($subs as $s) { $s->assigned_to = $eng->id; $s->saveQuietly(); }

    return ['eng' => $eng, 'project' => $project, 'workflow' => $workflow, 'phase' => $phase, 'next' => $next, 'subs' => $subs];
}

test('disabling ONE subtask skips only it; the phase and sibling subtasks continue', function () {
    $s = phaseWithSubtasks(2);
    [$a, $b] = [$s['subs'][0], $s['subs'][1]];
    expect(in_array($a->fresh()->status, ['open', 'in_progress'], true))->toBeTrue();

    $a->fresh()->skip();

    expect($a->fresh()->status)->toBe('skipped');
    expect(in_array($b->fresh()->status, ['open', 'in_progress'], true))->toBeTrue(); // sibling untouched
    expect(in_array($s['phase']->fresh()->status, ['open', 'in_progress'], true))->toBeTrue(); // phase still running
});

test('a disabled subtask does not block the phase from completing', function () {
    $s = phaseWithSubtasks(2);
    [$a, $b] = [$s['subs'][0], $s['subs'][1]];

    $a->fresh()->skip();                                   // disable one
    $b->fresh()->update(['status' => 'done']);             // finish the other
    $s['phase']->fresh()->complete();                      // phase closes — skipped sub doesn't block

    expect($s['phase']->fresh()->status)->toBe('done');
    expect(isActive($s['next']))->toBeTrue();              // and the next phase opens
});

test('re-enabling a subtask returns it to the active phase', function () {
    $s = phaseWithSubtasks(2);
    $a = $s['subs'][0];

    $a->fresh()->skip();
    expect($a->fresh()->status)->toBe('skipped');

    $a->fresh()->unskip();
    expect(in_array($a->fresh()->status, ['open', 'in_progress'], true))->toBeTrue();
});

test('only admin/PM can disable a subtask (engineer rejected over HTTP)', function () {
    $s = phaseWithSubtasks(2);

    $this->actingAs($s['eng'])
        ->postJson("/subtasks/{$s['subs'][0]->id}/skip")
        ->assertForbidden();

    expect($s['subs'][0]->fresh()->status)->not->toBe('skipped');
});

test('admin can disable + re-enable a subtask over HTTP', function () {
    $s = phaseWithSubtasks(2);
    $admin = skipAdmin();
    $sub = $s['subs'][0];

    $this->actingAs($admin)->postJson("/subtasks/{$sub->id}/skip")->assertOk();
    expect($sub->fresh()->status)->toBe('skipped');

    $this->actingAs($admin)->postJson("/subtasks/{$sub->id}/unskip")->assertOk();
    expect($sub->fresh()->status)->not->toBe('skipped');
});

test('only admin/PM can skip a task (engineer is rejected)', function () {
    $s = sequentialWorkflow(2);
    $eng = $s['eng'];

    $this->actingAs($eng)
        ->postJson("/tasks/{$s['tasks'][1]->id}/skip")
        ->assertForbidden();

    expect($s['tasks'][1]->fresh()->status)->not->toBe('skipped');
});

test('admin can skip and unskip a task over HTTP', function () {
    $s = sequentialWorkflow(3);
    $s['tasks'][1]->complete();              // T2 current
    $admin = skipAdmin();

    $this->actingAs($admin)
        ->postJson("/tasks/{$s['tasks'][2]->id}/skip")
        ->assertOk();
    expect($s['tasks'][2]->fresh()->status)->toBe('skipped');
    expect(isActive($s['tasks'][3]))->toBeTrue();

    $this->actingAs($admin)
        ->postJson("/tasks/{$s['tasks'][2]->id}/unskip")
        ->assertOk();
    expect($s['tasks'][2]->fresh()->status)->not->toBe('skipped');
});

test('a settled (done) task cannot be disabled', function () {
    $s = sequentialWorkflow(2);
    $s['tasks'][1]->complete();
    expect($s['tasks'][1]->fresh()->status)->toBe('done');

    $s['tasks'][1]->skip();                  // no-op
    expect($s['tasks'][1]->fresh()->status)->toBe('done');
});
