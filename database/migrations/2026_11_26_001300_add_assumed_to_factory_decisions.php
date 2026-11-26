<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The answer an agent goes ahead with while the person has not answered. A question with one does not stop the run;
     * the person corrects it instead of unblocking it.
     */
    public function up(): void
    {
        Schema::table('factory_decisions', function (Blueprint $table): void {
            $table->string('assumed', 300)->nullable()->after('options');
        });
    }

    public function down(): void
    {
        Schema::table('factory_decisions', fn (Blueprint $table) => $table->dropColumn('assumed'));
    }
};
