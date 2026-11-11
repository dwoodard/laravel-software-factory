<?php

namespace Database\Seeders;

use App\Models\FactoryInstance;
use Illuminate\Database\Seeder;

class AgentSeeder extends Seeder
{
    /** Every factory gets the agent and prompt of the preset it was built from, with the default tools. */
    public function run(): void
    {
        FactoryInstance::query()->doesntHave('agents')->each(
            fn (FactoryInstance $factory) => $factory->createDefaultAgent(data_get($factory->settings, 'preset'))
        );
    }
}
