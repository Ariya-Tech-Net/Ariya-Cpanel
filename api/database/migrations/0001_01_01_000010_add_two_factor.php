<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();          // encrypted
            $table->text('two_factor_recovery')->nullable();        // encrypted JSON of hashed codes
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->boolean('telegram_approve')->default(false);   // approve sign-ins with a Telegram button
        });
    }

    public function down(): void
    {
        Schema::table('admins', fn (Blueprint $table) => $table->dropColumn(['two_factor_secret', 'two_factor_recovery', 'two_factor_confirmed_at', 'telegram_approve']));
    }
};
