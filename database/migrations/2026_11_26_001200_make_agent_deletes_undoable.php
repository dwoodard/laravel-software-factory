<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A deleted page is kept, marked deleted, so a person can undo it from the activity log. A dismissed work item keeps
     * the status it had, so undoing the dismissal puts it back where it was.
     */
    public function up(): void
    {
        Schema::table('factory_pages', function (Blueprint $table): void {
            $table->softDeletes();
        });
        Schema::table('factory_work_items', function (Blueprint $table): void {
            $table->string('status_before_dismiss')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('factory_pages', fn (Blueprint $table) => $table->dropSoftDeletes());
        Schema::table('factory_work_items', fn (Blueprint $table) => $table->dropColumn('status_before_dismiss'));
    }
};
