<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A template change the keeper writes itself, in the meta-factory's own working copy of this repository: the commit it
     * started from, the commit it asks about, its patch, its files and the checks it passed. One yes from a person accepts
     * the code; once it is pulled onto the server it lands and activates. Builder changes leave these empty.
     */
    public function up(): void
    {
        Schema::table('factory_template_changes', function (Blueprint $table): void {
            // builder: built as a work item by the builder factory. direct: written by the keeper in the meta-factory's copy.
            $table->string('mode', 16)->default('builder');
            $table->string('base_commit', 40)->nullable();
            $table->string('commit', 40)->nullable();
            $table->string('patch_path')->nullable();
            $table->json('files')->nullable();
            $table->json('checks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('factory_template_changes', fn (Blueprint $table) => $table->dropColumn(['mode', 'base_commit', 'commit', 'patch_path', 'files', 'checks']));
    }
};
