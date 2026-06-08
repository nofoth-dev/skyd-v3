<?php

namespace Database\Seeders;

use App\Models\Tsr;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TsrSeeder extends Seeder
{
    /**
     * Real catalog from the firm's TSR sheet, with the main/subtask hierarchy
     * the firm actually uses (rebuilt 2026-06-07 to match production).
     *
     * Several sheet "phases" are container TSRs (kind=main) that own a set of
     * sub-rows (kind=subtask). Example: the "Arch" phase (240h) contains
     * "Architecture concept" + "Visit, Arch Meeting". A subtask TSR carries no
     * method/hours of its own — method/factor come from the parent and the
     * hours are sliced from the parent's K at runtime (see Subtask::rebalanceFor
     * and WorkflowTask::created, which materialises these subtasks whenever a
     * main task pointing at a parent TSR is created).
     *
     * Catalog row shape:
     *   [name, method, expect_hours, actual_hours]                 — plain main
     *   [name, method, expect_hours, actual_hours, [subtask, ...]] — phase + subs
     *
     * expect_hours = 0 and actual_hours = null where the sheet was blank ("—").
     * Subtask rows inherit method=null, expect_hours=0, actual_hours=null.
     */
    public function run(): void
    {
        DB::table('tsr_user')->delete();
        Tsr::query()->delete();

        $order = 0;

        foreach ($this->catalog() as $row) {
            $name     = $row[0];
            $method   = $row[1];
            $expect   = $row[2] ?? 0;
            $actual   = $row[3] ?? null;
            $subtasks = $row[4] ?? [];

            $parent = Tsr::create([
                'name'         => $name,
                'method'       => $method,
                'expect_hours' => $expect,
                'actual_hours' => $actual,
                'kind'         => 'main',
                'case'         => 'Normal',
                'factor'       => 1.00,
                'order'        => ++$order,
            ]);

            foreach ($subtasks as $subName) {
                Tsr::create([
                    'name'          => $subName,
                    'method'        => null, // inherits method/factor from the parent
                    'expect_hours'  => 0,
                    'actual_hours'  => null,
                    'kind'          => 'subtask',
                    'parent_tsr_id' => $parent->id,
                    'case'          => 'Normal',
                    'factor'        => 1.00,
                    'order'         => ++$order,
                ]);
            }
        }
    }

    /**
     * Ordered catalog, mirroring the sheet top-to-bottom. Phase rows carry
     * their subtask list as the 5th element.
     */
    private function catalog(): array
    {
        return [
            // Monthly / quarterly responsibilities (Resp.)
            ['Archiving - M',                    'Resp',      4,   4],
            ['Ops Management- M',                'Resp',      24,  24],
            ['Arch& Civil Coordinator-M',        'Resp',      32,  32],
            ['Arch& Civil Comunicator-M',        'Resp',      60,  60],
            ['Int. Coordinator-M',               'Resp',      16,  16],
            ['Int. Comunicator-M',               'Resp',      24,  24],
            ['Interior Freelancer Leading-M',    'Resp',      24,  24],
            ['Structure Freelancer Leading -M',  'Resp',      24,  24],
            ['Office Printed paper- M',          'Resp',      8,   8],
            ['contracror/ Supplier meeting-M',   'Resp',      4,   4],
            ['Leaves and Evaluation- M',         'Resp',      23,  23],
            ['Business Development- Q',          'Resp',      24,  24],

            // Sales / pre-design
            ['Client Contract Prepartion',       'waterfall', 8,   1],
            ['Client Meeting',                   'waterfall', 2,   2],
            ['Sales Meeting',                    'waterfall', 2,   2],
            ['Visit, Arch Meeting follow up',    'waterfall', 16,  3],

            // Architecture concept phase
            ['Arch',    'agile', 240, 8, [
                'Architecture concept',
                'Visit, Arch Meeting',
            ]],

            // Facade phase
            ['Facade',  'agile', 120, 65, [
                'Facade/F/N.V',
                'additintal Side',
                'Landscape',
                'Combine & subm.',
            ]],

            ['2nd Payment',         'accounting', 0,  null],
            ['ARCH ARCHIVING',      'waterfall', 40, 2],
            ['BIM',                 'waterfall', 40, 24],

            // Structure phase
            ['Stuct',   'agile', 96, 12, [
                'STRC. Design Coo.',
                'Stuct. CHECK',
            ]],

            ['BIM CHECK',           'waterfall', 16, 2],
            ['Non-approved Delivery','waterfall', 16, 2],
            ['Munisiplity Submission','agile',   16, 4],
            ['Basic MEP',           'waterfall', 80, 2],
            ['Nama Submission',     'agile',     8,  1],
            ['MEP(Arch2-3)',        'waterfall', 40, 16],

            // Architecture submission / delivery phase
            ['ARCH Subm', 'waterfall', 40, 16, [
                'ARCH Finalizing',
                'ARCH Printing',
                'ARCH Folding',
                'ARCH Delivery',
                'Arch Vid',
            ]],

            // Interior design
            ['Sales Meeting — Interior', 'waterfall', 24,  4],
            ['Plans+MEP(Int.)',          'waterfall', 120, 28],
            ['Moodboard, Int, Meeting',  'waterfall', 16,  3],

            // Interior rooms — first pass
            ['Int. P1 6', 'agile', 120, 72, [
                'Hall',
                'Majlis',
                'Master',
                'Dressing',
                'Wash',
                'Master Bathroom',
                'Combine & subm. int.',
            ]],

            // Interior rooms — second pass
            ['Int.P2 6', 'agile', 120, 72, [
                'Room',
                'Dining',
                'Kitchen',
                'Bathroom',
                'Loundry',
                'Lobby',
            ]],

            // Shop drawings
            ['SH.D P1',                 'waterfall', 120, 40],
            ['SH.D P2',                 'waterfall', 120, 40],
            ['Add SH.D (1)',            'waterfall', 64,  16],
            ['Land SH.D',               'waterfall', 160, 24],
            ['MEP - M.Bath Modificatin','waterfall', 40,  1],
            ['3ird Payment',            'accounting', 0,   null],

            // Interior submission / delivery phase
            ['Int Subm.', 'waterfall', 40, null, [
                'Int. Printing',
                'Int. Folding',
                'Int. Delivery',
                'Vid-Interior',
            ]],

            // Commercial
            ['Commercial Design',                'agile',     56, 40],
            ['Commercial SH.D(Including W,S&P)',  'waterfall', 40, 32],

            // Misc
            ['Unique Task',                  'ops',      40, 1],
            ['prob. Sloving',                'Complain', 8,  2],
            ['Retargeting(Package Upgrade)', null,       0,  null],
            ['Leave',                        'leave',    8,  8],

            // Quarterly development (Resp.)
            ['Workshop - Q',                   'Resp', 176, 12],
            ['Knowledge Sharing',              'Resp', 176, 8],
            ['Training- Q',                    'Resp', 176, 24],
            ['Meeting Room Screen - Q',        'Resp', 176, 16],
            ['Competitor Feasibility Study - Q','Resp', 176, 8],
            ['Development Meeting - Q',        'Resp', 176, 4],
            ['Programming & System Update- Q', 'Resp', 176, 8],

            // Finance triggers (auto-create payments — see WorkflowTask::autoCreateContractPayment)
            ['Won Contract-100',          'Finance', 0, null],
            ['Won Contract-66',           'Finance', 0, null],
            ['Won Contract-33',           'Finance', 0, null],
            ['Accepted Tender Suggestion','Finance', 0, null],
            ['Won Tender',                'Finance', 0, null],
            ['Upgrade Contract',          'Finance', 0, null],
        ];
    }
}
