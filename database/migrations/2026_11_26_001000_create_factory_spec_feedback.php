<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a person did to a spec an agent drafted, and why: an edit (criteria removed, added or changed) or a draft sent
     * back to the lead with a note. The trial reads it to see what the lead keeps getting wrong.
     */
    public function up(): void
    {
        Schema::create('factory_spec_feedback', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('work_item_id')->constrained('factory_work_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->text('note')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('factory_work_items', function (Blueprint $table): void {
            $table->timestamp('spec_sent_back_at')->nullable()->after('spec_opened_at');
        });
    }

    public function down(): void
    {
        Schema::table('factory_work_items', fn (Blueprint $table) => $table->dropColumn('spec_sent_back_at'));
        Schema::dropIfExists('factory_spec_feedback');
    }
};
