<?php

namespace Database\Seeders;

use App\Models\Tsr;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use Illuminate\Database\Seeder;

class WorkflowTemplateSeeder extends Seeder
{
    /**
     * Templates rebuilt 2026-05-25 against the real TSR catalog. Phases run
     * sales → architecture → structure → MEP → municipality → interior →
     * landscape → delivery, mirroring the firm's villa flow.
     *
     *   Golden  — fast-track architecture-only package.
     *   Diamond — architecture + structure + MEP + municipality submission.
     *   VIP     — full white-glove: Diamond plus per-room interior, landscape,
     *             shop drawings and printing/video deliverables.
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
                    'Architecture Finalizing',
                    'Munisiplity Submission',
                    'ARCH submission',
                ],
            ],
            [
                'name'        => 'Diamond',
                'description' => 'Architecture + structure + MEP coordination, finishing at architectural submission and printing.',
                'tasks'       => [
                    'Client Contract Prepartion',
                    'Visit, Arch Meeting follow up',
                    'Architecture concept',
                    'Architecture Finalizing',
                    'Facade / F / N.V',
                    'BIM',
                    'STRC. Design Coo.',
                    'Basic MEP',
                    'MEP (Arch 2-3)',
                    'Munisiplity Submission',
                    'ARCH submission',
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
                    'Architecture Finalizing',
                    'Facade / F / N.V',
                    'BIM',
                    'BIM CHECK',
                    'STRC. Design Coo.',
                    'Stuct. CHECK',
                    'Basic MEP',
                    'Electric Coo.',
                    'MEP (Arch 2-3)',
                    'Munisiplity Submission',
                    'ARCH submission',
                    'Moodboard, Int, Meeting follow up',
                    'Plans + MEP (Int.)',
                    'Hall',
                    'Majlis',
                    'Master',
                    'Master Bathroom',
                    'Kitchen',
                    'SH.D (6)',
                    'Landscape',
                    'Land SH.D',
                    'ARCH Printing',
                    'Int. Printing',
                    'Arch Vid',
                    'Vid - Interior',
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
