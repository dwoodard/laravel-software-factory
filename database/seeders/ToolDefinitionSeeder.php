<?php

namespace Database\Seeders;

use App\Models\ToolDefinition;
use Illuminate\Database\Seeder;

class ToolDefinitionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        ToolDefinition::factory()->count(3)->create();
    }
}
