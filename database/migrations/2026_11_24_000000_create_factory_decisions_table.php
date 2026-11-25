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
     * Questions an agent puts to a person, with the answers. Existing agents are given ask_person, and existing leads
     * interrupt_member, once: a tool added after an agent was created is not enabled for it.
     */
    public function up(): void
    {
        Schema::create('factory_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('factory_agents')->nullOnDelete();
            $table->string('conversation_id', 36)->nullable();
            $table->string('question', 500);
            $table->json('options')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->text('answer')->nullable();
            $table->foreignId('answered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });

        $agents = DB::table('factory_agents')->get(['id', 'role']);
        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if ($agents->isEmpty()) {
            return;
        }

        ToolRegistry::sync();
        $ask = ToolDefinition::query()->where('name', 'ask_person')->value('id');
        $interrupt = ToolDefinition::query()->where('name', 'interrupt_member')->value('id');
        foreach ($agents as $agent) {
            // Only adds a missing row. An agent that already has the tool, on or off, keeps its setting.
            $ask && DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $agent->id, 'tool_id' => $ask, 'enabled' => true]);
            $interrupt && $agent->role === 'lead' && DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $agent->id, 'tool_id' => $interrupt, 'enabled' => true]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_decisions');
    }
};
