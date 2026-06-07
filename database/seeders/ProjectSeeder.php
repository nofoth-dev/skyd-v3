<?php

namespace Database\Seeders;

use App\Models\client;
use App\Models\Project;
use Illuminate\Database\Seeder;

class ProjectSeeder extends Seeder
{
    /**
     * Three demo projects, all running the firm's single "Gold" workflow
     * template but at different complexity so the factor math (area / lod /
     * priority) gets exercised across the seeded data:
     *
     *   - Acme Studio Loft       → Gold · standard · area 400
     *   - Nile Townhouse         → Gold · priority · area 600
     *   - Sahara Family Compound → Gold · critical · area 800
     *
     * Plus one consultancy project with area=-1 (the "area doesn't apply"
     * sentinel) used by the KPI short-circuit branch in SeederTest. It
     * intentionally has no workflow so the test can wire up an ad-hoc task.
     */
    public function run(): void
    {
        // Drop any leftover projects from previous seed runs so we never
        // end up with both the old Tower A and the new Studio Loft side by
        // side on a re-seed. Cascade clears workflows/tasks/subtasks/etc.
        Project::query()->delete();

        $clients = client::all()->keyBy('name');

        $projects = [
            [
                'client'     => 'Acme Holdings',
                'name'       => 'Acme Studio Loft',
                'sign_date'  => '2026-04-10',
                'start_date' => '2026-05-01',
                'lod'        => '300',
                'area'       => 400,
                'priority'   => 'standard',
                'address'    => 'Al Khuwair, Muscat',
                'status'     => 'in_progress',
            ],
            [
                'client'     => 'Nile Developers',
                'name'       => 'Nile Townhouse',
                'sign_date'  => '2026-03-22',
                'start_date' => '2026-05-04',
                'lod'        => '300',
                'area'       => 600,
                'priority'   => 'priority',
                'address'    => 'Qurum, Muscat',
                'status'     => 'in_progress',
            ],
            [
                'client'     => 'Sahara Estates',
                'name'       => 'Sahara Family Compound',
                'sign_date'  => '2026-04-28',
                'start_date' => '2026-05-10',
                'lod'        => '400',
                'area'       => 800,
                'priority'   => 'critical',
                'address'    => 'Seeb, Muscat',
                'status'     => 'in_progress',
            ],
            // area = -1 → "area doesn't apply" sentinel. FactorCalculator::kpiPoint
            // short-circuits past both the area adjustment AND the factor/case
            // multipliers in this branch (KPI = baseline × scale, nothing else).
            [
                'client'     => 'Acme Holdings',
                'name'       => 'Acme Advisory Retainer',
                'sign_date'  => '2026-05-05',
                'start_date' => '2026-05-15',
                'lod'        => '300',
                'area'       => -1,
                'priority'   => 'standard',
                'address'    => 'Ruwi, Muscat',
                'status'     => 'in_progress',
            ],
        ];

        foreach ($projects as $p) {
            $client = $clients[$p['client']] ?? null;
            if (! $client) continue;

            Project::updateOrCreate(
                ['name' => $p['name'], 'client_id' => $client->id],
                [
                    'sign_date'  => $p['sign_date'],
                    'start_date' => $p['start_date'],
                    'lod'        => $p['lod'],
                    'area'       => $p['area'],
                    'priority'   => $p['priority'],
                    'address'    => $p['address'],
                    'status'     => $p['status'],
                ]
            );
        }
    }
}
