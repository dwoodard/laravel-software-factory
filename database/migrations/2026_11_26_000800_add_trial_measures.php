<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the two-week trial measures beyond runs, steps and cost: how long a person spends on a spec and on a change,
     * how long the change would have taken by hand, why a change was rejected, and whether the person had to edit the spec.
     */
    public function up(): void
    {
        Schema::table('factory_change_sets', function (Blueprint $table): void {
            $table->timestamp('review_opened_at')->nullable()->after('status');
            $table->unsignedSmallInteger('manual_estimate_minutes')->nullable()->after('decision_reason');
            $table->string('reject_category')->nullable()->after('manual_estimate_minutes');
        });

        Schema::table('factory_work_items', function (Blueprint $table): void {
            $table->string('spec_drafted_by')->nullable()->after('spec_status');
            $table->timestamp('spec_drafted_at')->nullable()->after('spec_drafted_by');
            $table->boolean('spec_edited')->default(false)->after('spec_drafted_at');
            $table->timestamp('spec_approved_at')->nullable()->after('spec_approved_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('factory_work_items', fn (Blueprint $table) => $table->dropColumn(['spec_drafted_by', 'spec_drafted_at', 'spec_edited', 'spec_approved_at']));
        Schema::table('factory_change_sets', fn (Blueprint $table) => $table->dropColumn(['review_opened_at', 'manual_estimate_minutes', 'reject_category']));
    }
};
