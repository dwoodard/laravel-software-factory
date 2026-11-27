<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The question a template change waits on before it lands: the person's yes is the gate, kept with the change. */
    public function up(): void
    {
        Schema::table('factory_template_changes', function (Blueprint $table): void {
            $table->foreignId('decision_id')->nullable()->after('work_item_id')->constrained('factory_decisions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('factory_template_changes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('decision_id');
        });
    }
};
