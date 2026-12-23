<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            // The private Telegram chat this admin controls the panel from.
            $table->string('telegram_chat_id', 32)->nullable()->unique();
            $table->string('telegram_name')->nullable();
            $table->boolean('telegram_notify')->default(true);
            $table->timestamp('telegram_linked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->dropUnique(['telegram_chat_id']);
            $table->dropColumn(['telegram_chat_id', 'telegram_name', 'telegram_notify', 'telegram_linked_at']);
        });
    }
};
