<?php

namespace Database\Seeders;

use App\Models\FactoryInstance;
use App\Models\Project;
use Illuminate\Database\Seeder;

class FactoryInstanceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Project::query()->each(fn (Project $p) => FactoryInstance::factory()->count(2)->for($p, 'project')->create());
    }
}
