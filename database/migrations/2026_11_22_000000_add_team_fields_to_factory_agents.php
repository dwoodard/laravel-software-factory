<?php

use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A factory's agents become a team: one lead and any number of members. The handle is how the team addresses a
     * member, and the lane is the kind of work it owns. A conversation the lead opened with a member points back at the
     * lead's conversation, so the member's reply can be reported there.
     */
    public function up(): void
    {
        Schema::table('factory_agents', function (Blueprint $table) {
            $table->string('role')->default('member')->after('name');
            $table->string('handle')->nullable()->after('role');
            $table->text('lane')->nullable()->after('handle');
            $table->unique(['factory_id', 'handle']);
        });

        Schema::table('factory_conversations', function (Blueprint $table) {
            $table->string('parent_conversation_id', 36)->nullable()->after('agent_id');
            $table->foreign('parent_conversation_id')->references('id')->on('factory_conversations')->nullOnDelete();
        });

        // The agent a factory already has becomes its lead. Any others become members, numbered in the order they were made.
        $leads = [];
        foreach (DB::table('factory_agents')->orderBy('id')->get(['id', 'factory_id'])->groupBy('factory_id') as $agents) {
            foreach ($agents->values() as $index => $agent) {
                DB::table('factory_agents')->where('id', $agent->id)->update($index === 0 ? ['role' => 'lead', 'handle' => 'lead'] : ['role' => 'member', 'handle' => "member-{$index}"]);
                $index === 0 && $leads[] = $agent->id;
            }
        }

        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if ($leads === []) {
            return;
        }

        ToolRegistry::sync();
        $tools = ToolDefinition::query()->whereIn('name', ['list_team', 'add_team_member', 'message_team_member'])->pluck('id');
        foreach ($leads as $lead) {
            foreach ($tools as $tool) {
                DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $lead, 'tool_id' => $tool, 'enabled' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('factory_conversations', function (Blueprint $table) {
            $table->dropForeign(['parent_conversation_id']);
            $table->dropColumn('parent_conversation_id');
        });

        Schema::table('factory_agents', function (Blueprint $table) {
            $table->dropUnique(['factory_id', 'handle']);
            $table->dropColumn(['role', 'handle', 'lane']);
        });
    }
};
