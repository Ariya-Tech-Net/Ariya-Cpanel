<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('monitor')->default(true);
            $table->string('uptime_state', 8)->nullable();      // up | down
            $table->timestamp('uptime_since')->nullable();
            $table->unsignedSmallInteger('uptime_fails')->default(0);
        });
        // Every check, kept 3 days (the 24-hour figures and the "why" of an outage).
        Schema::create('uptime_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->boolean('ok');
            $table->unsignedSmallInteger('status')->nullable();
            $table->unsignedInteger('ms')->nullable();
            $table->string('error')->nullable();
            $table->timestamp('checked_at')->index();
            $table->index(['site_id', 'checked_at']);
        });
        // One row per site and day, kept 90 days (the 30-day chart).
        Schema::create('uptime_days', function (Blueprint $table) {
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('checks')->default(0);
            $table->unsignedInteger('up')->default(0);
            $table->unsignedBigInteger('ms_total')->default(0);
            $table->primary(['site_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uptime_days');
        Schema::dropIfExists('uptime_checks');
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn(['monitor', 'uptime_state', 'uptime_since', 'uptime_fails']));
    }
};
