<?php

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Services\FactorCalculator;
use Database\Seeders\ClientSeeder;
use Database\Seeders\ProjectSeeder;
use Database\Seeders\TsrSeeder;
use Database\Seeders\UserSeeder;
use Database\Seeders\WorkflowSeeder;
use Database\Seeders\WorkflowTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * End-to-end smoke test that runs the full seeder chain and verifies the
 * cross-references the seeders rely on (emails, TSR names, project links)
 * actually resolve. This previously broke silently — TsrSeeder used
 * `@skyd.local` emails while UserSeeder created `@skyd.om` ones, so the
 * keyBy('email') lookups returned null and every TSR ended up with an
 * empty eligibility list and every seeded task with assigned_to=null.
 */
beforeEach(function () {
    $this->seed([
        UserSeeder::class,
        TsrSeeder::class,
        WorkflowTemplateSeeder::class,
        ClientSeeder::class,
        ProjectSeeder::class,
        WorkflowSeeder::class,
    ]);
});

test('users seed lands the full 10-person roster', function () {
    // Updated 2026-05-20: roster expanded with Mahmoud / Sirine / Rayan
    // engineers, and the original Sara/Khaled/Omar/Yara renamed.
    expect(User::count())->toBe(10);
    expect(User::pluck('email')->sort()->values()->all())->toEqual([
        'abd.al.haleem@skyd.om', 'al.azhar@skyd.om', 'amar@skyd.om',
        'eman@skyd.om', 'khadija@skyd.om', 'layla@skyd.om',
        'mahmoud@skyd.om', 'nawar@skyd.om', 'rayan@skyd.om', 'sirine@skyd.om',
    ]);
});

test('Nawar holds both PM (primary) and engineer (secondary) roles', function () {
    $nawar = User::where('email', 'nawar@skyd.om')->first();
    expect($nawar)->not->toBeNull();
    expect($nawar->role)->toBe('pm');
    expect($nawar->secondaryRoles()->pluck('role')->all())->toEqual(['engineer']);
});

test('Nawar only exists once (duplicate seed entry was removed)', function () {
    expect(User::where('email', 'nawar@skyd.om')->count())->toBe(1);
});

test('TSR catalog seeded with the firm\'s 70+ task types', function () {
    // The 2026-05-25 catalog rewrite seeds every TSR with an empty
    // eligibility pivot — empty = open to all (per Tsr::eligibleUsers
    // docstring), and the firm will pick eligible engineers per-TSR in
    // the /tsr-page UI rather than baking assignments into the seed.
    // We just verify the catalog actually landed.
    expect(Tsr::where('kind', 'main')->count())->toBeGreaterThan(50);
    expect(Tsr::where('name', 'Architecture concept')->exists())->toBeTrue();
    expect(Tsr::where('name', 'STRC. Design Coo.')->exists())->toBeTrue();
    expect(Tsr::where('name', 'Land SH.D')->exists())->toBeTrue();
});

test('projects seed persists distinct area values (not all 400)', function () {
    // Before the fillable fix, the seeder tried to set 400/600/800/-1 but
    // Eloquent silently dropped the assignment and every project ended up
    // with the default 400.
    $areas = Project::orderBy('id')->pluck('area')->all();
    expect($areas)->toContain(400, 600, 800, -1);
});

test('projects seed persists distinct priorities', function () {
    $priorities = Project::pluck('priority')->unique()->sort()->values()->all();
    expect($priorities)->toEqual(['critical', 'priority', 'standard']);
});

test('Leave TSR exists with method=leave (so KPI short-circuits to null)', function () {
    // Renamed from "Paid Leave" → "Leave" in the 2026-05-25 catalog rewrite.
    $tsr = Tsr::where('name', 'Leave')->first();
    expect($tsr)->not->toBeNull();
    expect($tsr->method)->toBe('leave');
});

test('Prob. Sloving TSR exists with method=Complain (added to enum 2026-05-25)', function () {
    // The Complain method was missing from the enum before the catalog
    // rewrite; the migration that added it lives alongside the new seed.
    $tsr = Tsr::where('name', 'Prob. Sloving')->first();
    expect($tsr)->not->toBeNull();
    expect($tsr->method)->toBe('Complain');
});

test('Acme Advisory Retainer project lands with area = -1 sentinel', function () {
    $advisory = Project::where('name', 'Acme Advisory Retainer')->first();
    expect($advisory)->not->toBeNull();
    expect($advisory->area)->toBe(-1);
});

test('seeded workflow tasks all carry assignees (no silent nulls)', function () {
    // Previously the WorkflowSeeder looked users up via @skyd.local keys
    // that resolved to null, so every seeded task got assigned_to=null.
    $tasks = WorkflowTask::all();
    expect($tasks->count())->toBeGreaterThan(0);
    foreach ($tasks as $t) {
        expect($t->assigned_to)
            ->not->toBeNull("Task '{$t->name}' has no assignee — email lookup likely missed");
    }
});

test('seeded tasks now have P (client_expected_finish) computed on first save', function () {
    // Bug #3 fix: WorkflowTask::saved hook checks wasRecentlyCreated, so
    // tasks created in seeders (with assigned_to + assigned_date set on
    // INSERT) get P/Q/S computed without needing a follow-up UPDATE.
    $assignedTasks = WorkflowTask::whereNotNull('assigned_to')
        ->whereNotNull('assigned_date')
        ->get();

    expect($assignedTasks->count())->toBeGreaterThan(0);

    foreach ($assignedTasks as $t) {
        expect($t->client_expected_finish)
            ->not->toBeNull("Task '{$t->name}' should have P after seeding");
        expect($t->actual_expected_finish)
            ->not->toBeNull("Task '{$t->name}' should have Q after seeding");
    }
});

test('Acme Advisory Retainer KPI uses area=-1 sentinel branch', function () {
    // For area=-1, KPI = baseline × scale only — the sentinel drops both
    // TSR.factor AND the case multiplier. Wire up an ad-hoc task on the
    // advisory project (seeded without a workflow) so the calc fires.
    $project = Project::where('name', 'Acme Advisory Retainer')->first();
    $tsr     = Tsr::where('name', 'Client Contract Prepartion')->first(); // baseline 8h
    $user    = User::where('email', 'nawar@skyd.om')->first();

    $workflow = \App\Models\Workflow::create([
        'project_id' => $project->id, 'name' => 'Advisory', 'status' => 'in_progress',
    ]);
    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Kick-off',
        'tsr_id' => $tsr->id, 'case' => 'edit',  // case would normally scale KPI by 0.27
        'assigned_to' => $user->id, 'assigned_date' => '2026-05-15',
    ]);

    // area=-1 short-circuits → KPI = 8 × 4 = 32 (factor + case IGNORED)
    $kpi = app(FactorCalculator::class)->kpiPoint($task->fresh()->load(['tsr', 'workflow.project']));
    expect($kpi)->toBe(32.0);
});

test('Sahara project area=800 actually persisted (not defaulted to 400)', function () {
    $sahara = Project::where('name', 'Sahara Family Compound')->first();
    expect($sahara)->not->toBeNull();
    expect($sahara->area)->toBe(800);
});

test('each project lands the right workflow template (Golden / Diamond / VIP)', function () {
    $byTemplate = [
        'Acme Studio Loft'       => 'Golden',
        'Nile Townhouse'         => 'Diamond',
        'Sahara Family Compound' => 'VIP',
    ];
    foreach ($byTemplate as $projectName => $templateName) {
        $project = Project::where('name', $projectName)->with('workflow.template')->first();
        expect($project)->not->toBeNull("Project '{$projectName}' missing");
        expect($project->workflow?->template?->name)->toBe($templateName, "Project '{$projectName}' should apply '{$templateName}'");
    }
});

test('workflow templates point at real TSRs', function () {
    $template = \App\Models\WorkflowTemplate::with('tasks.tsr')->where('name', 'VIP')->first();
    expect($template)->not->toBeNull();
    expect($template->tasks->count())->toBeGreaterThan(0);
    foreach ($template->tasks as $t) {
        expect($t->tsr)->not->toBeNull("Template task '{$t->name}' has no TSR");
    }
});
