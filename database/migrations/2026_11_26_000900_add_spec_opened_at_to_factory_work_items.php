<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When the owner first opened a drafted spec, so the trial can measure how long reviewing a spec takes a person. */
    public function up(): void
    {
        Schema::table('factory_work_items', function (Blueprint $table): void {
            $table->timestamp('spec_opened_at')->nullable()->after('spec_drafted_at');
        });
    }

    public function down(): void
    {
        Schema::table('factory_work_items', fn (Blueprint $table) => $table->dropColumn('spec_opened_at'));
    }
};
