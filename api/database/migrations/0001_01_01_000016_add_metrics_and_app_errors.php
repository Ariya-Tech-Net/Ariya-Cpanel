<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row a minute (panel:metrics), kept 8 days.
        Schema::create('metrics', function (Blueprint $table) {
            $table->id();
            $table->timestamp('taken_at')->index();
            $table->float('cpu')->nullable();
            $table->float('mem')->nullable();
            $table->float('disk')->nullable();
            $table->float('load1')->nullable();
            $table->unsignedBigInteger('rx')->nullable(); // bytes received since boot (all interfaces but lo)
            $table->unsignedBigInteger('tx')->nullable();
        });
        // Errors from the hosted Laravel apps' logs (panel:log-watch), one row per kind of error.
        Schema::create('app_errors', function (Blueprint $table) {
            $table->id();
            $table->string('app', 300);
            $table->string('signature', 40);
            $table->string('level', 20);
            $table->text('message');
            $table->string('location', 400)->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->unsignedInteger('unsent')->default(0);
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable()->index();
            $table->timestamp('notified_at')->nullable();
            $table->unique(['app', 'signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_errors');
        Schema::dropIfExists('metrics');
    }
};
