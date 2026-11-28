<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factory_room_messages', function (Blueprint $table): void {
            // Paths of pictures a person attached, on the private disk in the factory's image folder. Null means none.
            $table->json('images')->nullable()->after('text');
        });
    }

    public function down(): void
    {
        Schema::table('factory_room_messages', fn (Blueprint $table) => $table->dropColumn('images'));
    }
};
