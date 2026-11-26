<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Notifications reach a person when something waits for them, so the factory runs without anyone watching. Each
     * person picks a channel. What waits is queued here and sent at most once every 15 minutes, outside quiet hours.
     * A sign-in link can open the item it is about.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('notification_settings')->nullable()->after('remember_token');
        });

        Schema::create('factory_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('kind');
            $table->string('line', 300);
            $table->unsignedBigInteger('work_item_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'sent_at']);
        });

        Schema::table('factory_login_links', function (Blueprint $table): void {
            $table->unsignedBigInteger('work_item_id')->nullable()->after('factory_id');
        });
    }

    public function down(): void
    {
        Schema::table('factory_login_links', fn (Blueprint $table) => $table->dropColumn('work_item_id'));
        Schema::dropIfExists('factory_notifications');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notification_settings'));
    }
};
