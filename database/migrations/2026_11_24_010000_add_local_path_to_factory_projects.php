<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The folder a project is in on the machine the server runs on, when an administrator registered one. It is a git source like a URL. */
    public function up(): void
    {
        Schema::table('factory_projects', function (Blueprint $table): void {
            $table->string('local_path', 500)->nullable()->after('repository_url');
        });
    }

    public function down(): void
    {
        Schema::table('factory_projects', fn (Blueprint $table) => $table->dropColumn('local_path'));
    }
};
