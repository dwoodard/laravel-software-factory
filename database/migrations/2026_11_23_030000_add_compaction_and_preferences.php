<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Compaction: a conversation that has grown long is summarized, and the agent is then given the summary in place of
     * the messages up to compacted_through. The messages stay, so a person can still read them.
     *
     * Preferences: short notes on how the people of a factory like things done. Every agent of the factory is told them.
     */
    public function up(): void
    {
        Schema::table('factory_conversations', function (Blueprint $table) {
            $table->longText('summary')->nullable()->after('turn_error');
            $table->string('compacted_through', 36)->nullable()->after('summary');
        });

        Schema::create('factory_preferences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('factory_id')->index();
            $table->string('text', 500);
            $table->string('created_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_preferences');
        Schema::table('factory_conversations', function (Blueprint $table) {
            $table->dropColumn(['summary', 'compacted_through']);
        });
    }
};
