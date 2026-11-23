<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** A lead used to start with the name "Agent". This renames the leads that still have it. A lead a person renamed keeps its name. */
    public function up(): void
    {
        DB::table('factory_agents')->where('role', 'lead')->where('name', 'Agent')->update(['name' => 'Lead']);
    }

    public function down(): void
    {
        // Left as it is: a lead named "Lead" may have been named that by hand since.
    }
};
