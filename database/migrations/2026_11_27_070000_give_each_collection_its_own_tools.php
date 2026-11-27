<?php

use App\Models\FactoryCollection;
use App\Models\ToolDefinition;
use App\Operations\Collections;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Collections had four shared tools (collection_save and the rest) that took the collection's key. Each collection now
     * has its own, named after it (notes_save). This removes the shared ones, with every agent's setting for them, and
     * gives each existing collection its own tools, on for its factory's lead.
     */
    public function up(): void
    {
        ToolDefinition::query()->whereIn('name', Collections::LEGACY_TOOLS)->delete();

        FactoryCollection::query()->with('factoryInstance')->each(function (FactoryCollection $collection): void {
            $collection->factoryInstance && Collections::for($collection->factoryInstance)->grantTools($collection);
        });
    }

    public function down(): void
    {
        // Left as it is: the shared tools are gone from the code, so restoring their rows would list tools nothing runs.
    }
};
