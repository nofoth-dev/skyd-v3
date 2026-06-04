<?php

namespace Database\Seeders;

use App\Models\Tsr;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use Illuminate\Database\Seeder;

class WorkflowTemplateSeeder extends Seeder
{
    /**
     * Templates realigned 2026-06-03 to the Q2-2026 TSR catalog (see TsrSeeder).
     * Phases run sales → architecture → structure → MEP → municipality →
     * interior → landscape → delivery, mirroring the firm's villa flow.
     *
     *   Golden  — fast-track architecture-only package.
     *   Diamond — architecture + structure + MEP + municipality submission.
     *   VIP     — full white-glove: Diamond plus per-room interior, landscape,
     *             shop drawings and printing/video deliverables.
     *
     * Task names below match the Q2-2026 catalog exactly. The previous catalog's
     * "ARCH submission" and "Electric Coo." have no equivalent in Q2-2026 and
     * were dropped; "Architecture Finalizing" → "ARCH Finalizing" and
     * "SH.D (6)" → "SH.D P1".
     */
    public function run(): void
    {
        $tsr = Tsr::all()->keyBy('name');

        $templates = [
            [
                'name'        => 'Golden',
                'description' => 'Fast-track core. Concept → finalising → municipality submission. No interior detailing or MEP.',
                'tasks'       => [
                    'Client Contract Prepartion',
                    'Architecture concept',
                    'ARCH Finalizing',
                    'Munisiplity Submission',
                ],
            ],
            [
                'name'        => 'Diamond',
                'description' => 'Architecture + structure + MEP coordination, finishing at architectural finalising and printing.',
                'tasks'       => [
                    'Client Contract Prepartion',
                    'Visit, Arch Meeting follow up',
                    'Architecture concept',
                    'ARCH Finalizing',
                    'Facade/F/N.V',
                    'BIM',
                    'STRC. Design Coo.',
                    'Basic MEP',
                    'MEP(Arch2-3)',
                    'Munisiplity Submission',
                    'ARCH Printing',
                ],
            ],
            [
                'name'        => 'VIP',
                'description' => 'White-glove villa package. Full architecture/structure/MEP, per-room interior, shop drawings, landscape and delivery.',
                'tasks'       => [
                    'Client Contract Prepartion',
                    'Visit, Arch Meeting follow up',
                    'Architecture concept',
                    'ARCH Finalizing',
                    'Facade/F/N.V',
                    'BIM',
                    'BIM CHECK',
                    'STRC. Design Coo.',
                    'Stuct. CHECK',
                    'Basic MEP',
                    'MEP(Arch2-3)',
                    'Munisiplity Submission',
                    'Moodboard, Int, Meeting',
                    'Plans+MEP(Int.)',
                    'Hall',
                    'Majlis',
                    'Master',
                    'Master Bathroom',
                    'Kitchen',
                    'SH.D P1',
                    'Landscape',
                    'Land SH.D',
                    'ARCH Printing',
                    'Int. Printing',
                    'Arch Vid',
                    'Vid-Interior',
                ],
            ],
        ];

        foreach ($templates as $t) {
            $template = WorkflowTemplate::updateOrCreate(
                ['name' => $t['name']],
                [
                    'description' => $t['description'],
                    'is_active'   => true,
                ]
            );

            $template->tasks()->delete();

            foreach ($t['tasks'] as $i => $tsrName) {
                $t_tsr = $tsr->get($tsrName);
                if (! $t_tsr) {
                    $this->command?->warn("TsrSeeder did not produce TSR '{$tsrName}' — skipped in template '{$t['name']}'.");
                    continue;
                }

                WorkflowTemplateTask::create([
                    'template_id' => $template->id,
                    'tsr_id'      => $t_tsr->id,
                    'name'        => $tsrName,
                    'order'       => $i,
                ]);
            }
        }
    }
}
