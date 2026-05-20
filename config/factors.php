<?php

/*
 * Two-stage hour model — see FactorCalculator.
 *
 *   Client hours (stored in workflow_tasks.expected_hours, shown as K · Client h):
 *       TSR.expect_hours * case * priority
 *       This is what we've promised the client. LOD/area do NOT touch it —
 *       they describe how the work is *delivered*, not what was quoted.
 *
 *   Actual hours (applied at scheduling time for Q · Expected):
 *       client_hours * lod * area * employee_factor
 *       LOD/area + the per-engineer factor only stretch the real effort.
 *
 * Sourced from the "Rules" tab (2026-05-20 spec):
 *   R1 Case factor       — Edit  ≈ 27%, Redesign ≈ 79%   (avg across TSRs)
 *   R2 Area factor       — 400 baseline, 600 ≈ 1.31×, 800 ≈ 1.51×
 *   R3 LOD factor        — 300 baseline, 200 ≈ 0.84, 400 ≈ 1.15
 *   R4 Priority factor   — Standard 100%, Priority 80%, Critical 65%
 *
 * Edit these in one place; FactorCalculator reads from here.
 */
return [

    'case' => [
        'Normal'   => 1.00,
        'edit'     => 0.27,
        'redesign' => 0.79,
    ],

    'area' => [
        'baseline' => 400,
        'lookup'   => [
            400 => 1.00,
            600 => 1.31,
            800 => 1.51,
        ],
    ],

    'lod' => [
        'baseline' => 300,
        'lookup'   => [
            200 => 0.84,
            300 => 1.00,
            400 => 1.15,
        ],
    ],

    'priority' => [
        'standard' => 1.00,
        'priority' => 0.80,
        'critical' => 0.65,
    ],

];
