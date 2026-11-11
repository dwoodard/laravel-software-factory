<?php

namespace Database\Seeders;

use App\Models\FactoryInstance;
use App\Models\WorkItem;
use Illuminate\Database\Seeder;

class WorkItemSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        FactoryInstance::query()->each(fn (FactoryInstance $f) => WorkItem::factory()->count(2)->for($f, 'factoryInstance')->create());
    }
}
