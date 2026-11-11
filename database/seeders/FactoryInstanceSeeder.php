<?php

namespace Database\Seeders;

use App\Models\FactoryInstance;
use App\Models\Project;
use App\Support\AgentPresets;
use Illuminate\Database\Seeder;

class FactoryInstanceSeeder extends Seeder
{
    /** Each sample project gets two factories built from presets. */
    public function run(): void
    {
        $plan = [
            'storefront' => ['code-review', 'maintainer'],
            'billing-service' => ['test-fixer', 'quality-monitor'],
            'docs-site' => ['release-notes', 'maintainer'],
        ];

        foreach ($plan as $slug => $presets) {
            $project = Project::query()->where('slug', $slug)->first();

            foreach ($presets as $key) {
                $preset = AgentPresets::all()[$key];
                FactoryInstance::query()->firstOrCreate(
                    ['project_id' => $project?->id, 'slug' => $key],
                    ['name' => $preset['name'], 'mission' => $preset['mission'], 'lifecycle' => $preset['lifecycle'], 'settings' => ['preset' => $key]],
                );
            }
        }
    }
}
