<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\FactoryInstance;
use Illuminate\Database\Seeder;

class AgentSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        FactoryInstance::query()->each(fn (FactoryInstance $f) => Agent::factory()->for($f, 'factoryInstance')->create());
    }
}
