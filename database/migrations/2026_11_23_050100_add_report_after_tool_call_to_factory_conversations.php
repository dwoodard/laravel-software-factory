<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A member that asks a teammate ends its turn without reporting to the lead. This keeps where that work began (the
     * id of the member's last tool call before it), so the report sent after the teammate's answer covers all of it.
     */
    public function up(): void
    {
        Schema::table('factory_conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('report_after_tool_call')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('factory_conversations', function (Blueprint $table): void {
            $table->dropColumn('report_after_tool_call');
        });
    }
};
