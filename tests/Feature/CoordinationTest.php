<?php

use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function coordAdmin(): User
{
    return User::create(['name' => 'Admin', 'email' => 'admin_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'admin']);
}

function coordPm(): User
{
    return User::create(['name' => 'PM', 'email' => 'pm_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'pm']);
}

function coordEngineer(): User
{
    return User::create(['name' => 'Eng', 'email' => 'eng_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
}

/**
 * Started workflow: task A open (its TSR carries a 2-day cycle), task B locked
 * behind it. The exact shape the Coordination board surfaces — open + next.
 */
function coordFixture(int $cycle = 2): array
{
    $client  = ClientModel::create(['name' => 'Acme']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'Tower P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);

    $openTsr = Tsr::create(['name' => 'Sales Meeting', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal', 'notification_cycle' => $cycle]);
    $nextTsr = Tsr::create(['name' => 'STRC. Design', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);

    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);
    $a = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'A', 'tsr_id' => $openTsr->id, 'order' => 0, 'case' => 'Normal']);
    $b = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'B', 'tsr_id' => $nextTsr->id, 'order' => 1, 'case' => 'Normal']);

    $workflow->refresh()->start();

    return compact('client', 'project', 'workflow', 'openTsr', 'nextTsr', 'a', 'b');
}

// ============================================================
// Access guard
// ============================================================

test('engineers cannot view the coordination board', function () {
    coordFixture();
    $this->actingAs(coordEngineer())->get('/coordination')->assertForbidden();
});

test('admin sees the open task and the next task per project', function () {
    coordFixture();

    $this->actingAs(coordAdmin())
        ->get('/coordination')
        ->assertOk()
        ->assertSee('Tower P')
        ->assertSee('Sales Meeting')   // open task (TSR name)
        ->assertSee('STRC. Design');   // next task in line
});

// ============================================================
// Manual "sent" flag rides the existing task PATCH (admin/PM only)
// ============================================================

test('admin can toggle coordination_sent without rescheduling', function () {
    $f = coordFixture();

    // Capture the schedule fields so we can assert the flag didn't disturb them.
    $before = $f['a']->fresh()->only(['client_expected_finish', 'actual_expected_finish', 'expected_hours']);

    $this->actingAs(coordAdmin())
        ->patchJson("/tasks/{$f['a']->id}", ['coordination_sent' => true])
        ->assertOk();

    $a = $f['a']->fresh();
    expect($a->coordination_sent)->toBeTrue();
    expect($a->only(['client_expected_finish', 'actual_expected_finish', 'expected_hours']))->toEqual($before);
});

test('an engineer cannot flip coordination_sent', function () {
    $f = coordFixture();
    $eng = coordEngineer();
    // Put the engineer on the task so they pass the assignee gate, then try.
    $f['a']->fresh()->update(['assigned_to' => $eng->id]);

    // Their branch only accepts employee_status — coordination_sent alone is a
    // missing-required-field 422, so the flag never lands.
    $this->actingAs($eng)
        ->patchJson("/tasks/{$f['a']->id}", ['coordination_sent' => true])
        ->assertStatus(422);

    expect($f['a']->fresh()->coordination_sent)->toBeFalse();
});

// ============================================================
// Recurring reminder command
// ============================================================

test('coordination:notify-cycles pings admin + pm when a cycle elapses, then re-anchors', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();
    $pm    = coordPm();

    // Back-date the open task past one full cycle.
    $f['a']->fresh()->forceFill(['opened_at' => Carbon::now()->subDays(5), 'coordination_notified_at' => null])->saveQuietly();

    $this->artisan('coordination:notify-cycles')->assertExitCode(0);

    expect($admin->fresh()->notifications()->count())->toBe(1);
    expect($pm->fresh()->notifications()->count())->toBe(1);
    expect($f['a']->fresh()->coordination_notified_at)->not->toBeNull();

    // Same-day re-run must not re-fire (anchor just moved to now).
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect($admin->fresh()->notifications()->count())->toBe(1);

    // One more cycle later → it recurs.
    Carbon::setTestNow(Carbon::now()->addDays(3));
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect($admin->fresh()->notifications()->count())->toBe(2);
    Carbon::setTestNow();
});

test('a TSR with no notification_cycle never reminds', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();

    // Strip the cycle and age the task — nothing should fire.
    $f['openTsr']->update(['notification_cycle' => null]);
    $f['a']->fresh()->forceFill(['opened_at' => Carbon::now()->subDays(30)])->saveQuietly();

    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect($admin->fresh()->notifications()->count())->toBe(0);
});

test('a held project is excluded from reminders', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();
    coordPm();

    $f['a']->fresh()->forceFill(['opened_at' => Carbon::now()->subDays(5)])->saveQuietly();
    // Freeze the project (quiet — we only need the status, not the lock cascade).
    $f['project']->fresh()->forceFill(['status' => 'hold'])->saveQuietly();

    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect($admin->fresh()->notifications()->count())->toBe(0);
});
