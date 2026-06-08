<?php

use App\Models\Project;
use App\Models\Tsr;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Services\FactorCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Build a workflow task wired to a project + client so the calculator can
 * follow the priority chain. Defaults give a deterministic baseline that
 * each test then overrides as needed.
 */
function makeTask(array $project = [], array $task = [], array $client = []): WorkflowTask
{
    $client  = ClientModel::create(['name' => 'C', ...$client]);
    $project = Project::create([
        'client_id' => $client->id,
        'name'      => 'P',
        'status'    => 'in_progress',
        'lod'       => '300',
        'area'      => 400,
        'priority'  => 'standard',
        ...$project,
    ]);
    $workflow = Workflow::create([
        'project_id' => $project->id,
        'name'       => 'W',
        'status'     => 'pending',
    ]);

    return WorkflowTask::make([
        'workflow_id' => $workflow->id,
        'name'        => 'T',
        'case'        => 'Normal',
        ...$task,
    ])->setRelation('workflow', $workflow->setRelation('project', $project->setRelation('client', $client)));
}

beforeEach(function () {
    $this->factor = app(FactorCalculator::class);
});

// ============================================================
// R1 — case factor
// ============================================================
test('case factor: Normal = 1.00', function () {
    expect($this->factor->caseFactor('Normal'))->toBe(1.00);
});

test('case factor: edit = 0.27', function () {
    expect($this->factor->caseFactor('edit'))->toBe(0.27);
});

test('case factor: redesign = 0.79', function () {
    expect($this->factor->caseFactor('redesign'))->toBe(0.79);
});

test('case factor: unknown case falls back to 1.0', function () {
    expect($this->factor->caseFactor('whatever'))->toBe(1.0);
});

// ============================================================
// R4 — priority factor
// ============================================================
test('priority factor: standard = 1.00', function () {
    expect($this->factor->priorityFactor('standard'))->toBe(1.00);
});

test('priority factor: priority = 0.80', function () {
    expect($this->factor->priorityFactor('priority'))->toBe(0.80);
});

test('priority factor: critical = 0.65', function () {
    expect($this->factor->priorityFactor('critical'))->toBe(0.65);
});

// ============================================================
// R3 — LOD factor
// ============================================================
test('LOD factor: 200 = 0.84', function () {
    expect($this->factor->lodFactor(200))->toBe(0.84);
});

test('LOD factor: 300 baseline = 1.00', function () {
    expect($this->factor->lodFactor(300))->toBe(1.00);
});

test('LOD factor: 400 = 1.15', function () {
    expect($this->factor->lodFactor(400))->toBe(1.15);
});

test('LOD factor accepts string keys', function () {
    expect($this->factor->lodFactor('300'))->toBe(1.00);
});

// ============================================================
// R2 — area factor
// ============================================================
test('area factor: 400 baseline = 1.00', function () {
    expect($this->factor->areaFactor(400))->toBe(1.00);
});

test('area factor: 600 = 1.31', function () {
    expect($this->factor->areaFactor(600))->toBe(1.31);
});

test('area factor: 800 = 1.51', function () {
    expect($this->factor->areaFactor(800))->toBe(1.51);
});

test('area factor: interpolates 500 between 400 and 600', function () {
    // Linear: 1.00 + (1.31 - 1.00) * (500-400)/(600-400) = 1.00 + 0.155 = 1.155
    expect($this->factor->areaFactor(500))->toEqualWithDelta(1.155, 0.0001);
});

test('area factor: interpolates 700 between 600 and 800', function () {
    // 1.31 + (1.51 - 1.31) * (700-600)/(800-600) = 1.31 + 0.10 = 1.41
    expect($this->factor->areaFactor(700))->toEqualWithDelta(1.41, 0.0001);
});

test('area factor: clamps below 400 to baseline', function () {
    expect($this->factor->areaFactor(100))->toBe(1.00);
});

test('area factor: clamps above 800 to top', function () {
    expect($this->factor->areaFactor(10000))->toBe(1.51);
});

// ============================================================
// clientFactor (case × priority) and complexityMultiplier (LOD × area)
// ============================================================
test('clientFactor = case × priority — Normal × standard', function () {
    $task = makeTask();
    expect($this->factor->clientFactor($task))->toBe(1.00);
});

test('clientFactor = case × priority — edit × critical', function () {
    $task = makeTask(['priority' => 'critical'], ['case' => 'edit']);
    // 0.27 × 0.65 = 0.1755
    expect($this->factor->clientFactor($task))->toEqualWithDelta(0.1755, 0.0001);
});

test('clientFactor defaults to standard priority when project priority is null', function () {
    // Priority lives on the project now (the client→project fallback was
    // removed when priority moved off the client). A null project priority
    // therefore defaults to 'standard' (1.0), not to any client value.
    $client  = ClientModel::create(['name' => 'C']);
    $project = (new Project([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod'       => '300', 'area' => 400, 'priority' => null,
    ]))->setRelation('client', $client);
    $workflow = (new Workflow([
        'project_id' => 1, 'name' => 'W', 'status' => 'pending',
    ]))->setRelation('project', $project);
    $task = WorkflowTask::make(['name' => 'T', 'case' => 'Normal'])
        ->setRelation('workflow', $workflow);

    // case Normal (1.0) × default priority (1.0) = 1.0
    expect($this->factor->clientFactor($task))->toEqualWithDelta(1.00, 0.0001);
});

test('complexityMultiplier = LOD × area — 300/400 baseline = 1.0', function () {
    $task = makeTask();
    expect($this->factor->complexityMultiplier($task))->toBe(1.00);
});

test('complexityMultiplier — 400 LOD × 600 area', function () {
    $task = makeTask(['lod' => '400', 'area' => 600]);
    // 1.15 × 1.31 = 1.5065
    expect($this->factor->complexityMultiplier($task))->toEqualWithDelta(1.5065, 0.0001);
});

// ============================================================
// clientHours = baseHours × priority ONLY (case does NOT reduce Client h)
// ============================================================
test('clientHours: 40h baseline × Normal × standard = 40h', function () {
    $task = makeTask();
    expect($this->factor->clientHours(40, $task))->toBe(40.0);
});

test('clientHours: case (edit/redesign) does NOT reduce Client h', function () {
    // 40 × 0.80 (priority) = 32 — the edit case is ignored for Client h.
    $task = makeTask(['priority' => 'priority'], ['case' => 'edit']);
    expect($this->factor->clientHours(40, $task))->toBe(32.0);
});

test('clientHours: 100h × critical, redesign ignored = 65h', function () {
    // 100 × 0.65 (critical) = 65 — redesign case does not touch Client h.
    $task = makeTask(['priority' => 'critical'], ['case' => 'redesign']);
    expect($this->factor->clientHours(100, $task))->toBe(65.0);
});

test('clientHours: result is rounded to 2 decimals', function () {
    // 33.33 × 0.65 = 21.6645 → 21.66
    $task = makeTask(['priority' => 'critical'], ['case' => 'edit']);
    expect($this->factor->clientHours(33.33, $task))->toBe(21.66);
});

// ============================================================
// actualHours — real-effort base (TSR.actual_hours) vs fallback to K
// ============================================================
test('actualBaseHours returns TSR.actual_hours when set, null otherwise', function () {
    $withActual = Tsr::create(['name' => 'A', 'kind' => 'main', 'method' => 'agile', 'expect_hours' => 240, 'actual_hours' => 8, 'case' => 'Normal']);
    $noActual   = Tsr::create(['name' => 'B', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);

    $t1 = makeTask(task: ['tsr_id' => $withActual->id])->setRelation('tsr', $withActual);
    $t2 = makeTask(task: ['tsr_id' => $noActual->id])->setRelation('tsr', $noActual);

    expect($this->factor->actualBaseHours($t1))->toBe(8.0);
    expect($this->factor->actualBaseHours($t2))->toBeNull();
});

test('actualHours uses TSR.actual_hours (real effort), not the billed expect_hours', function () {
    // billed 240, real 8; LOD 300 / area 400 (neutral) / Normal / standard → 8
    $tsr = Tsr::create(['name' => 'Arch', 'kind' => 'main', 'method' => 'agile', 'expect_hours' => 240, 'actual_hours' => 8, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id, 'case' => 'Normal'])->setRelation('tsr', $tsr);
    expect($this->factor->actualHours($task))->toBe(8.0);
});

test('actualHours scales the real base by LOD × area', function () {
    // 8 × LOD 400 (1.15) × area 400 (1.0) = 9.2
    $tsr = Tsr::create(['name' => 'Arch', 'kind' => 'main', 'method' => 'agile', 'expect_hours' => 240, 'actual_hours' => 8, 'case' => 'Normal']);
    $task = makeTask(['lod' => '400'], ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->actualHours($task))->toBe(9.2);
});

test('actualHours applies case × priority to the real base', function () {
    // 8 × edit (0.27) × standard (1.0) × neutral complexity = 2.16
    $tsr = Tsr::create(['name' => 'Arch', 'kind' => 'main', 'method' => 'agile', 'expect_hours' => 240, 'actual_hours' => 8, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id, 'case' => 'edit'])->setRelation('tsr', $tsr);
    expect($this->factor->actualHours($task))->toBe(2.16);
});

test('actualHours falls back to stored K × complexity when TSR.actual_hours is unset', function () {
    // No actual_hours on the TSR → use the stored expected_hours (K) × LOD/area.
    // Normal case (1.0): K=40, LOD 400 → 40 × 1.0 × 1.15 = 46.
    $tsr = Tsr::create(['name' => 'B', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = makeTask(['lod' => '400'], ['tsr_id' => $tsr->id, 'expected_hours' => 40])->setRelation('tsr', $tsr);
    expect($this->factor->actualHours($task))->toBe(46.0);
});

test('complexityMultiplier is 1.0 for ops / Resp tasks (LOD/area do not apply)', function () {
    $ops  = Tsr::create(['name' => 'Ops',  'kind' => 'main', 'method' => 'ops',  'expect_hours' => 2, 'actual_hours' => 2, 'case' => 'Normal']);
    $resp = Tsr::create(['name' => 'Resp', 'kind' => 'main', 'method' => 'Resp', 'expect_hours' => 4, 'actual_hours' => 4, 'case' => 'Normal']);
    // LOD 400 (1.15) × area 600 (1.31) = 1.5065 for an ordinary task.
    $opsTask  = makeTask(['lod' => '400', 'area' => 600], ['tsr_id' => $ops->id])->setRelation('tsr', $ops);
    $respTask = makeTask(['lod' => '400', 'area' => 600], ['tsr_id' => $resp->id])->setRelation('tsr', $resp);
    expect($this->factor->complexityMultiplier($opsTask))->toBe(1.0)
        ->and($this->factor->complexityMultiplier($respTask))->toBe(1.0);
});

test('actualHours for an ops task ignores LOD/area (operational work is fixed)', function () {
    // ops, actual_hours 2, LOD 400 (1.15) → stays 2, not 2.3.
    $ops = Tsr::create(['name' => 'Ops', 'kind' => 'main', 'method' => 'ops', 'expect_hours' => 2, 'actual_hours' => 2, 'case' => 'Normal']);
    $task = makeTask(['lod' => '400'], ['tsr_id' => $ops->id, 'case' => 'Normal'])->setRelation('tsr', $ops);
    expect($this->factor->actualHours($task))->toBe(2.0);
});

test('actualHours fallback re-applies the case factor (Client h no longer carries it)', function () {
    // K holds base × priority only; the fallback must layer case back on so
    // Actual h still reflects edit/redesign. K=40, edit (0.27), LOD 400 (1.15):
    // 40 × 0.27 × 1.15 = 12.42.
    $tsr = Tsr::create(['name' => 'B2', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = makeTask(['lod' => '400'], ['tsr_id' => $tsr->id, 'expected_hours' => 40, 'case' => 'edit'])->setRelation('tsr', $tsr);
    expect($this->factor->actualHours($task))->toBe(12.42);
});

// ============================================================
// KPI Point — separate formula from client hours
// ============================================================
test('KPI: baseline 40, area 400, case Normal = 160', function () {
    // 40 × 4 × [1 + (400-400)/800] × 1.0 = 160
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toBe(160.0);
});

test('KPI: baseline 40, area 600, case Normal — applies linear area adjustment', function () {
    // 40 × 4 × [1 + (600-400)/800] × 1.0 = 160 × 1.25 = 200
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = makeTask(['area' => 600], ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toEqualWithDelta(200.0, 0.01);
});

test('KPI: task case scales via the 4-rule case factor (Normal ideal, edit/redesign reduce)', function () {
    // Baseline 40, area 400, TSR.factor 1 — case is the only varying multiplier.
    //   Normal:   40 × 4 × 1 × 1 × 1.00 = 160
    //   edit:     40 × 4 × 1 × 1 × 0.27 =  43.2
    //   redesign: 40 × 4 × 1 × 1 × 0.79 = 126.4
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $normalTask   = makeTask(task: ['tsr_id' => $tsr->id, 'case' => 'Normal'])->setRelation('tsr', $tsr);
    $editTask     = makeTask(task: ['tsr_id' => $tsr->id, 'case' => 'edit'])->setRelation('tsr', $tsr);
    $redesignTask = makeTask(task: ['tsr_id' => $tsr->id, 'case' => 'redesign'])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($normalTask))->toBe(160.0);
    expect($this->factor->kpiPoint($editTask))->toBe(43.2);
    expect($this->factor->kpiPoint($redesignTask))->toBe(126.4);
});

test('KPI: TSR.factor (column H) scales the result', function () {
    // 40 × 4 × 1 × 0.5 = 80
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'factor' => 0.5, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toBe(80.0);
});

test('KPI: leave method returns null', function () {
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'leave', 'expect_hours' => 8, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toBeNull();
});

test('KPI: area = -1 sentinel skips both area and the TSR factor', function () {
    // 40 × 4 = 160 (no area, no factor — matches sheet IF(M="-", I*4) branch)
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'factor' => 0.5, 'case' => 'Normal']);
    $task = makeTask(['area' => -1], ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toBe(160.0);
});

test('KPI: area = 0 collapses to the area=400 result (not a 2× penalty)', function () {
    // 40 × 4 × 1 = 160 — same as area=400 because the sheet's M="" branch
    // (((I*4) + (0-400)/800 × (I*4)) × H × 2) reduces algebraically to I*4*H.
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = makeTask(['area' => 0], ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toBe(160.0);
});

test('KPI: no baseline returns null', function () {
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 0, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->kpiPoint($task))->toBeNull();
});

test('expectedTimeFromKpi: KPI ÷ scale', function () {
    // KPI 160 → 160/4 = 40h
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->expectedTimeFromKpi($task))->toBe(40.0);
});

test('expectedTimeFromKpi: leave method falls back to 8h', function () {
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'leave', 'expect_hours' => 8, 'case' => 'Normal']);
    $task = makeTask(task: ['tsr_id' => $tsr->id])->setRelation('tsr', $tsr);
    expect($this->factor->expectedTimeFromKpi($task))->toBe(8.0);
});

// ============================================================
// breakdown — sanity check that returns all factors
// ============================================================
test('breakdown returns all five factor components plus totals', function () {
    $task = makeTask(['priority' => 'priority', 'lod' => '400', 'area' => 600], ['case' => 'edit']);
    $b = $this->factor->breakdown($task);

    expect($b['case'])->toBe(0.27)
        ->and($b['priority'])->toBe(0.80)
        ->and($b['lod'])->toBe(1.15)
        ->and($b['area'])->toBe(1.31)
        ->and($b['client'])->toEqualWithDelta(0.216, 0.0001)   // 0.27 × 0.80
        ->and($b['complexity'])->toEqualWithDelta(1.5065, 0.0001) // 1.15 × 1.31
        ->and($b['total'])->toEqualWithDelta(0.216 * 1.5065, 0.001);
});
