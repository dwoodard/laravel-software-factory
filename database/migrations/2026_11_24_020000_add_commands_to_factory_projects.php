<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The named commands a project owner has set for the project, such as setup and test. Only an owner can write them. */
    public function up(): void
    {
        Schema::table('factory_projects', function (Blueprint $table): void {
            $table->json('commands')->nullable()->after('local_path');
        });
    }

    public function down(): void
    {
        Schema::table('factory_projects', fn (Blueprint $table) => $table->dropColumn('commands'));
    }
};
