<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The template state of a factory, as data. A blueprint is a key with numbered versions; one version per key is active
     * and is what new factories start from. Its change log is append-only, like a factory's. The mailbox carries messages
     * between factories on this server.
     */
    public function up(): void
    {
        Schema::create('factory_blueprints', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64);
            $table->unsignedInteger('version');
            // draft, active or retired. One active version per key, set by a person.
            $table->string('status', 16)->default('draft');
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('body');
            $table->string('cloned_from_key', 64)->nullable();
            $table->unsignedInteger('cloned_from_version')->nullable();
            $table->string('created_by');
            $table->timestamps();
            $table->unique(['key', 'version']);
            $table->index(['key', 'status']);
        });

        Schema::create('factory_blueprint_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('blueprint_key', 64);
            $table->unsignedInteger('version');
            // seed, clone, change, backport, activate, retire
            $table->string('kind', 16);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->string('decided_by');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['blueprint_key', 'id']);
        });

        Schema::create('factory_mailbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('from_factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('to_factory_id')->constrained('factory_instances')->cascadeOnDelete();
            // The conversation the message started with the receiving factory's lead, where its answer is.
            $table->string('conversation_id', 36)->nullable();
            $table->string('sent_by');
            $table->text('message');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['from_factory_id', 'id']);
            $table->index(['to_factory_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_mailbox');
        Schema::dropIfExists('factory_blueprint_changes');
        Schema::dropIfExists('factory_blueprints');
    }
};
