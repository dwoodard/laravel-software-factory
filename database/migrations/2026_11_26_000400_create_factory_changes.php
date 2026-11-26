<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The factory's change log: only changes to how it works (prompts, tools, models, duties, checks), each with its
     * before and after, the reason, and who decided. Append-only: rows are never updated, and go only with the factory.
     */
    public function up(): void
    {
        Schema::create('factory_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('kind');
            $table->string('subject');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->string('decided_by');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['factory_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_changes');
    }
};
