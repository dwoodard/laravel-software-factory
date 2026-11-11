<?php

namespace Database\Seeders;

use App\Tools\ToolRegistry;
use Illuminate\Database\Seeder;

class ToolDefinitionSeeder extends Seeder
{
    /** Records the tools the platform ships. */
    public function run(): void
    {
        ToolRegistry::sync();
    }
}
