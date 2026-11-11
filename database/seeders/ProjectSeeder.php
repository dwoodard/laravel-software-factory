<?php

namespace Database\Seeders;

use App\Models\Project;
use Illuminate\Database\Seeder;

class ProjectSeeder extends Seeder
{
    /** Sample projects for local development. They are ordinary projects, nothing in the platform knows about them. */
    public function run(): void
    {
        foreach ([
            ['name' => 'Storefront', 'slug' => 'storefront', 'repository_url' => 'git@example.com:acme/storefront.git'],
            ['name' => 'Billing Service', 'slug' => 'billing-service', 'repository_url' => 'git@example.com:acme/billing-service.git'],
            ['name' => 'Docs Site', 'slug' => 'docs-site', 'repository_url' => 'git@example.com:acme/docs-site.git'],
        ] as $project) {
            Project::query()->firstOrCreate(['slug' => $project['slug']], $project);
        }
    }
}
