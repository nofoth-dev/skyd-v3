<?php

namespace Database\Seeders;

use App\Models\client;
use Illuminate\Database\Seeder;

class ClientSeeder extends Seeder
{
    public function run(): void
    {
        $clients = [
            ['name' => 'Acme Holdings',     'email' => 'ops@acme.com',     'phone' => '+20 100 111 2222', 'address' => 'Cairo',       'priority' => 'standard'],
            ['name' => 'Nile Developers',   'email' => 'pm@nile.dev',      'phone' => '+20 100 333 4444', 'address' => 'Alexandria',  'priority' => 'priority'],
            ['name' => 'Sahara Estates',    'email' => 'contact@sahara.co','phone' => '+20 100 555 6666', 'address' => 'Giza',        'priority' => 'critical'],
        ];

        foreach ($clients as $c) {
            client::updateOrCreate(['name' => $c['name']], $c);
        }
    }
}
