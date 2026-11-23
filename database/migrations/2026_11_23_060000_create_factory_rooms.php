<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Team conversations ("rooms"): one shared thread that several agents and the people of the project post into.
     * Each agent in a room has a conversation of its own where the room's new messages arrive, and a mark for how far it has read.
     */
    public function up(): void
    {
        Schema::create('factory_rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            // Counted per factory and shown as C-1, C-2, …
            $table->unsignedInteger('number');
            $table->string('title');
            $table->string('status')->default('open');
            // The person agents' turns in this room run for.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['factory_id', 'number']);
        });

        Schema::create('factory_room_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('room_id')->constrained('factory_rooms')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('factory_agents')->cascadeOnDelete();
            $table->uuid('conversation_id')->nullable();
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->timestamps();
            $table->unique(['room_id', 'agent_id']);
        });

        Schema::create('factory_room_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('room_id')->constrained('factory_rooms')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('factory_agents')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // The sender's name when it was sent, kept so a removed member's messages still say who wrote them.
            $table->string('author');
            // Handles of the members this message asks to respond. Empty means nobody was named.
            $table->json('to');
            $table->text('text');
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('factory_instances', function (Blueprint $table): void {
            // How the team talks, when a person has changed it. Null means the built-in text.
            $table->text('conversation_prompt')->nullable();
        });

        Schema::table('factory_project_user', function (Blueprint $table): void {
            // What the team calls this person. Null means their account name.
            $table->string('team_name', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('factory_project_user', fn (Blueprint $table) => $table->dropColumn('team_name'));
        Schema::table('factory_instances', fn (Blueprint $table) => $table->dropColumn('conversation_prompt'));
        Schema::dropIfExists('factory_room_messages');
        Schema::dropIfExists('factory_room_members');
        Schema::dropIfExists('factory_rooms');
    }
};
