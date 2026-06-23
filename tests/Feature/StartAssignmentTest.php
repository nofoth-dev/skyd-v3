<?php

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function saPm(): User
{
    return User::create(['name' => 'PM', 'email' => 'pm_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'pm']);
}

function saEngineer(string $name = 'Eng'): User
{
    return User::create(['name' => $name, 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
}

/** A just-started project: first task open + auto-started, UNASSIGNED. */
function startedProject(Tsr $tsr): array
{
    $client  = ClientModel::create(['name' => 'C']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard', 'start_date' => '2026-07-01',
    ]);
    $wf   = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);
    $task = WorkflowTask::create(['workflow_id' => $wf->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'order' => 0, 'case' => 'Normal']);
    $wf->refresh()->start();

    return compact('project', 'wf', 'task');
}

test('start-units returns the active, unassigned entry task with eligible employees', function () {
    $tsr = Tsr::create(['name' => 'Survey', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $f   = startedProject($tsr);
    $eng = saEngineer();

    $res = $this->actingAs(saPm())->getJson("/projects/{$f['project']->id}/start-units")->assertOk();

    $res->assertJsonPath('needs_assignment', true);
    $res->assertJsonPath('units.0.unit_id', $f['task']->id);
    $res->assertJsonPath('units.0.is_subtask', false);
    expect(collect($res->json('units.0.ranked'))->pluck('id'))->toContain($eng->id);
});

test('start-units ranks eligible employees by their delay on that TSR (best first)', function () {
    $tsr  = Tsr::create(['name' => 'Survey', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $slow = saEngineer('Slow');
    $fast = saEngineer('Fast');

    // History on this TSR: slow avg +5d (2 done), fast avg -2d (2 done).
    $hwf = Workflow::create(['project_id' => Project::create(['client_id' => ClientModel::create(['name' => 'H'])->id, 'name' => 'H', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard', 'start_date' => '2026-01-01'])->id, 'name' => 'H', 'status' => 'in_progress']);
    foreach ([[$slow, 5], [$slow, 5], [$fast, -2], [$fast, -2]] as [$u, $d]) {
        $t = WorkflowTask::create(['workflow_id' => $hwf->id, 'name' => 'h', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'assigned_to' => $u->id, 'status' => 'done']);
        $t->forceFill(['delay_working_days' => $d])->saveQuietly();
    }

    $f = startedProject($tsr);
    $ranked = collect($this->actingAs(saPm())->getJson("/projects/{$f['project']->id}/start-units")->assertOk()->json('units.0.ranked'));

    // Fast (less delay) ranks above Slow.
    expect($ranked->search(fn ($r) => $r['id'] === $fast->id))
        ->toBeLessThan($ranked->search(fn ($r) => $r['id'] === $slow->id));
    expect((float) $ranked->firstWhere('id', $fast->id)['avg_delay'])->toBe(-2.0);
});

test('a phase with subtasks offers its open unassigned CHILDREN, never the phase', function () {
    $tsr = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $f   = startedProject($tsr);
    // Give the (now open) task two open subtasks — the units we assign.
    $s1 = Subtask::create(['task_id' => $f['task']->id, 'tsr_id' => $tsr->id, 'name' => 'c1', 'order' => 0, 'case' => 'Normal', 'status' => 'open']);
    $s2 = Subtask::create(['task_id' => $f['task']->id, 'tsr_id' => $tsr->id, 'name' => 'c2', 'order' => 1, 'case' => 'Normal', 'status' => 'open']);

    $units = collect($this->actingAs(saPm())->getJson("/projects/{$f['project']->id}/start-units")->assertOk()->json('units'));
    $ids   = $units->pluck('unit_id')->all();

    expect($ids)->toContain($s1->id)->toContain($s2->id);
    expect($ids)->not->toContain($f['task']->id);
    expect($units->every(fn ($u) => $u['is_subtask'] === true))->toBeTrue();
});

test('engineers cannot read start-units', function () {
    $tsr = Tsr::create(['name' => 'Survey', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $f   = startedProject($tsr);

    $this->actingAs(saEngineer())->getJson("/projects/{$f['project']->id}/start-units")->assertForbidden();
});
