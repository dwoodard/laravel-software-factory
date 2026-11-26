<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an agent does in a coding pipeline: plan, develop, test or review. The role (lead or member) stays as it is.
     * Factories already made from the Dev team template get the duties the template now gives, by the names it used.
     */
    public function up(): void
    {
        Schema::table('factory_agents', function (Blueprint $table): void {
            $table->string('duty')->default('none')->after('role');
        });

        // MySQL writes the JSON with a space after the colon, SQLite without.
        $factories = DB::table('factory_instances')->where(fn ($q) => $q->where('settings', 'like', '%"template":"dev-team"%')->orWhere('settings', 'like', '%"template": "dev-team"%'))->pluck('id');
        DB::table('factory_agents')->whereIn('factory_id', $factories)->where('role', 'lead')->update(['duty' => 'planner']);
        foreach (['Developer' => 'developer', 'Tester' => 'tester', 'Code reviewer' => 'reviewer', 'Reviewer' => 'reviewer'] as $name => $duty) {
            DB::table('factory_agents')->whereIn('factory_id', $factories)->where('role', 'member')->where('name', $name)->update(['duty' => $duty]);
        }
    }

    public function down(): void
    {
        Schema::table('factory_agents', fn (Blueprint $table) => $table->dropColumn('duty'));
    }
};
