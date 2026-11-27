<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Collections: a harness that only stores records, defined as data. A factory gets its collections from its blueprint;
     * its agents save, list, read and delete records through the four collection tools, and people see them in Settings.
     */
    public function up(): void
    {
        Schema::create('factory_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('key', 40);
            $table->string('name', 80);
            $table->string('about', 500)->nullable();
            // [{name, type, required, about}], as the blueprint defined them.
            $table->json('fields');
            $table->timestamps();
            $table->unique(['factory_id', 'key']);
        });

        Schema::create('factory_collection_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('collection_id')->constrained('factory_collections')->cascadeOnDelete();
            $table->json('data');
            $table->string('created_by');
            $table->string('updated_by')->nullable();
            $table->unsignedInteger('update_count')->default(0);
            $table->timestamps();
            $table->index(['collection_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_collection_records');
        Schema::dropIfExists('factory_collections');
    }
};
