<?php

namespace Database\Seeders;

use App\Models\client;
use Illuminate\Database\Seeder;

class ClientSeeder extends Seeder
{
    public function run(): void
    {
        $clients = [
            ['name' => 'Acme Holdings',     'email' => 'ops@acme.com',     'phone' => '+968 1111 2222'],
            ['name' => 'Nile Developers',   'email' => 'pm@nile.dev',      'phone' => '+968 3333 4444'],
            ['name' => 'Sahara Estates',    'email' => 'contact@sahara.co','phone' => '+968 5555 6666'],
        ];

        foreach ($clients as $c) {
            client::updateOrCreate(['name' => $c['name']], $c);
        }
    }
}
