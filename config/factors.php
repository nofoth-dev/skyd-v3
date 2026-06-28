<?php

/*
 * Two-stage hour model — see FactorCalculator.
 *
 *   Client hours (stored in workflow_tasks.expected_hours, shown as K · Client h):
 *       TSR.expect_hours * priority
 *       This is what we've promised the client. case / LOD / area do NOT touch
 *       it (case excluded since 2026-06-07) — they describe how the work is
 *       *delivered*, not what was quoted.
 *
 *   Actual hours (applied at scheduling time for Q · Expected):
 *       actual_base * case * priority * lod * area * employee_factor
 *       Base is TSR.actual_hours (real-effort estimate), else K. case / LOD /
 *       area + the per-engineer factor only stretch the real effort.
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

    /*
     * KPI Point — column O in Eman's master sheet, plus the firm-side
     * extension that drops case (edit/redesign) into the formula so engineer
     * scoring tracks the reduced K when scope shrinks.
     *
     *   KPI = (Baseline × kpi_scale)
     *         × [ 1 + (Area − area_baseline) / area_span ]
     *         × TSR.factor          (column H on the sheet, defaults to 1.0)
     *         × case                (4-rule factor — see 'case' block above)
     *
     *   Expected Time (column L) = KPI / kpi_scale  (defaults to fallback_hours
     *     when KPI is null / TSR method is "leave").
     *
     * Baseline = `tsrs.expect_hours` (the "Base line Time(400)" sheet column).
     * The case multiplier is an extension on top of the bare sheet formula —
     * the sheet itself uses only TSR.factor. See FactorCalculator::kpiPoint
     * for the matching edge cases (area = -1 sentinel, area = null fallback,
     * method = leave).
     */
    'kpi' => [
        'scale'          => 4,    // KPI Point = hours × 4
        'fallback_hours' => 8,    // default when KPI is null/leave
        'area_baseline'  => 400,
        'area_span'      => 800,  // (Area − 400) / 800 = linear adjustment
    ],

];
