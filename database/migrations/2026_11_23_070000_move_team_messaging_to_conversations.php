<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agents now talk only in team conversations. The three tools of the private handoff path are taken away from every
     * agent, the mark a waiting handoff kept is dropped, and a message records the work its sender did before sending it.
     */
    public function up(): void
    {
        $gone = DB::table('factory_tools')->whereIn('name', ['message_team_member', 'ask_teammate', 'read_member_conversation'])->pluck('id');
        DB::table('factory_agent_tool')->whereIn('tool_id', $gone)->delete();
        DB::table('factory_tools')->whereIn('id', $gone)->delete();

        Schema::table('factory_conversations', function (Blueprint $table): void {
            $table->dropColumn('report_after_tool_call');
        });

        Schema::table('factory_room_messages', function (Blueprint $table): void {
            // The tools the sender called in that turn before it sent this, from the record of its tool calls. Null for a person's message.
            $table->text('work')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('factory_room_messages', fn (Blueprint $table) => $table->dropColumn('work'));
        Schema::table('factory_conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('report_after_tool_call')->nullable();
        });
    }
};
