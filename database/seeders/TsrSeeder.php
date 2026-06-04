<?php

namespace Database\Seeders;

use App\Models\Tsr;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TsrSeeder extends Seeder
{
    /**
     * Real catalog from the Q2-2026 SkyD Task Report (TSR sheet).
     *
     * Columns: name | method | expect_hours (client-promised) | actual_hours.
     * Source method values ("Resp.", "Waterfull", "Agile", "Ops.", "Complain",
     * "Finance") are normalised to the tsrs.method enum
     * (Resp · waterfall · agile · ops · Finance · Complain). Blank methods ("—")
     * stay null.
     *
     * Merged "Expected H." cells in the sheet (marked "(group: 120)" /
     * "(group: 40)") give every row in the group the FULL group total — e.g.
     * Facade, Additional Side and Landscape each get 120. Blank expected hours
     * become 0; blank actual time becomes null ("0" actual stays 0).
     *
     * The sheet lists "Sales Meeting" twice (a 2h sales row and a 24h interior
     * row). The second is stored as "Sales Meeting — Interior" so name lookups
     * (templates, subtask parents) stay unambiguous.
     */
    public function run(): void
    {
        DB::table('tsr_user')->delete();
        Tsr::query()->delete();

        foreach ($this->catalog() as $row) {
            Tsr::create([
                'name'         => $row[0],
                'method'       => $row[1],
                'expect_hours' => $row[2] ?? 0,
                'actual_hours' => $row[3] ?? null,
                'kind'         => 'main',
                'case'         => 'Normal',
                'factor'       => 1.00,
            ]);
        }
    }

    /**
     * [name, method, expect_hours, actual_hours].
     * expect_hours = 0 and actual_hours = null where the sheet was blank ("—").
     */
    private function catalog(): array
    {
        return [
            // Monthly / quarterly responsibilities (Resp.)
            ['Archiving - M',                          'Resp',      4,   4],
            ['Ops Management- M',                      'Resp',      24,  24],
            ['Arch& Civil Coordinator-M',             'Resp',      32,  32],
            ['Arch& Civil Comunicator-M',             'Resp',      60,  60],
            ['Int. Coordinator-M',                     'Resp',      16,  16],
            ['Int. Comunicator-M',                     'Resp',      24,  24],
            ['Interior Freelancer Leading-M',          'Resp',      24,  24],
            ['Structure Freelancer Leading -M',        'Resp',      24,  24],
            ['Office Printed paper- M',                'Resp',      8,   8],
            ['contracror/ Supplier meeting-M',         'Resp',      4,   4],
            ['Leaves and Evaluation- M',               'Resp',      23,  23],
            ['Business Development- Q',                'Resp',      24,  24],

            // Sales / pre-design
            ['Client Contract Prepartion',             'waterfall', 8,   1],
            ['Client Meeting',                         'waterfall', 2,   2],
            ['Sales Meeting',                          'waterfall', 2,   2],
            ['Visit, Arch Meeting follow up',          'waterfall', 16,  3],

            // Architecture concept (group: 120)
            ['Architecture concept',                   'agile',     120, 4],
            ['Visit, Arch Meeting',                    'agile',     120, 4],
            ['Facade/F/N.V',                           'agile',     120, 20],
            ['additintal Side',                        'agile',     120, 4],
            ['Landscape',                              'waterfall', 120, 1],
            ['Combine & subm.',                        'agile',     120, 40],
            ['2nd Payment',                            'waterfall', 0,   null],

            // Architecture production
            ['ARCH ARCHIVING',                         'waterfall', 40,  2],
            ['BIM',                                    'waterfall', 40,  24],
            ['BIM CHECK',                              'waterfall', 16,  2],
            ['STRC. Design Coo.',                      'agile',     80,  8],
            ['Stuct. CHECK',                           'agile',     16,  4],
            ['Non-approved Delivery',                  'waterfall', 16,  2],
            ['Munisiplity Submission',                 'agile',     16,  4],
            ['Basic MEP',                              'waterfall', 80,  2],
            ['Nama Submission',                        'agile',     8,   1],
            ['MEP(Arch2-3)',                           'waterfall', 40,  16],

            // Architecture delivery (group: 40)
            ['ARCH Finalizing',                        'waterfall', 40,  8],
            ['ARCH Printing',                          'waterfall', 40,  2],
            ['ARCH Folding',                           'waterfall', 40,  1],
            ['ARCH Delivery',                          'waterfall', 40,  1],
            ['Arch Vid',                               'waterfall', 40,  4],

            // Interior design
            ['Sales Meeting — Interior',               'waterfall', 24,  4],
            ['Plans+MEP(Int.)',                        'waterfall', 120, 28],
            ['Moodboard, Int, Meeting',                'waterfall', 16,  3],

            // Interior rooms — first pass (group: 120)
            ['Hall',                                   'agile',     120, 16],
            ['Majlis',                                 'agile',     120, 16],
            ['Master',                                 'agile',     120, 16],
            ['Dressing',                               'agile',     120, 8],
            ['Wash',                                   'agile',     120, 4],
            ['Master Bathroom',                        'agile',     120, 12],
            ['Combine & subm. int.',                   null,        0,   null],

            // Interior rooms — second pass (group: 120)
            ['Room',                                   'agile',     120, 16],
            ['Dining',                                 'agile',     120, 16],
            ['Kitchen',                                'agile',     120, 16],
            ['Bathroom',                               'agile',     120, 8],
            ['Loundry',                                'agile',     120, 8],
            ['Lobby',                                  'agile',     120, 8],

            // Shop drawings
            ['SH.D P1',                                'waterfall', 120, 40],
            ['SH.D P2',                                'waterfall', 120, 40],
            ['Add SH.D (1)',                           'waterfall', 64,  16],
            ['Land SH.D',                              'waterfall', 160, 24],
            ['MEP - M.Bath Modificatin',               'waterfall', 40,  1],
            ['3ird Payment',                           null,        0,   null],

            // Interior delivery (group: 40)
            ['Int. Printing',                          null,        40,  0],
            ['Int. Folding',                           null,        40,  0],
            ['Int. Delivery',                          null,        40,  1],
            ['Vid-Interior',                           'waterfall', 0,   1],

            // Commercial
            ['Commercial Design',                      'agile',     56,  40],
            ['Commercial SH.D(Including W,S&P)',       'waterfall', 40,  32],

            // Misc
            ['Unique Task',                            'ops',       40,  1],
            ['prob. Sloving',                          'Complain',  8,   2],
            ['Retargeting(Package Upgrade)',           null,        0,   null],
            ['Leave',                                  null,        8,   8],

            // Quarterly development (Resp.)
            ['Workshop - Q',                           'Resp',      176, 12],
            ['Knowledge Sharing',                      'Resp',      176, 8],
            ['Training- Q',                            'Resp',      176, 24],
            ['Meeting Room Screen - Q',                'Resp',      176, 16],
            ['Competitor Feasibility Study - Q',       'Resp',      176, 8],
            ['Development Meeting - Q',                'Resp',      176, 4],
            ['Programming & System Update- Q',         'Resp',      176, 8],

            // Finance triggers (auto-create payments — see WorkflowTask::autoCreateContractPayment)
            ['Won Contract-100',                       'Finance',   0,   null],
            ['Won Contract-66',                        'Finance',   0,   null],
            ['Won Contract-33',                        'Finance',   0,   null],
            ['Accepted Tender Suggestion',             'Finance',   0,   null],
            ['Won Tender',                             'Finance',   0,   null],
            ['Upgrade Contract',                       'Finance',   0,   null],
        ];
    }
}
