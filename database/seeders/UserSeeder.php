<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // `extra` = secondary roles. A PM who also does engineering work
        // gets the engineer secondary role so they appear in the TSR
        // eligibility picker and can be assigned tasks directly.
        // Emails are lowercased and use a single canonical domain so the
        // TSR + workflow seeders (which look users up by exact email key)
        // resolve correctly — previously the mixed-case + `.local` keys
        // they referenced silently returned null, leaving every TSR
        // ineligible and every seeded task unassigned.
        $users = [
            ['name' => 'Amar Admin',       'email' => 'amar@skyd.om',   'role' => 'admin',              'extra' => []],
            ['name' => 'Sara PM',          'email' => 'sara@skyd.om',   'role' => 'pm',                 'extra' => ['engineer']],
            ['name' => 'Eman Engineer',    'email' => 'eman@skyd.om',   'role' => 'engineer',           'extra' => []],
            ['name' => 'Khaled Engineer',  'email' => 'khaled@skyd.om', 'role' => 'engineer',           'extra' => []],
            ['name' => 'Layla Freelancer', 'email' => 'layla@skyd.om',  'role' => 'freelancer',         'extra' => []],
            ['name' => 'Omar Finance',     'email' => 'omar@skyd.om',   'role' => 'finance',            'extra' => []],
            ['name' => 'Yara BizDev',      'email' => 'yara@skyd.om',   'role' => 'business developer', 'extra' => []],
        ];

        foreach ($users as $u) {
            $user = User::updateOrCreate(
                ['email' => $u['email']],
                [
                    'name'     => $u['name'],
                    'role'     => $u['role'],
                    'password' => Hash::make('password'),
                ]
            );

            // Replace secondary roles to match the seed exactly.
            $user->secondaryRoles()->delete();
            foreach ($u['extra'] as $r) {
                $user->secondaryRoles()->create(['role' => $r]);
            }
        }
    }
}
