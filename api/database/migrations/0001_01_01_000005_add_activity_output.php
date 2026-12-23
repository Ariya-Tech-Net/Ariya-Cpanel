<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The log of each action: the commands it ran on the server and their output. */
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->longText('output')->nullable()->after('details');
            $table->unsignedInteger('duration_ms')->nullable()->after('output');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropColumn(['output', 'duration_ms']);
        });
    }
};
