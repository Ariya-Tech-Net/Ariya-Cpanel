<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The busiest apps each minute (panel:metrics → helper proc-usage), kept 8 days like the metrics.
        Schema::create('process_samples', function (Blueprint $table) {
            $table->id();
            $table->timestamp('taken_at')->index();
            $table->string('kind', 16);      // pm2, php, project, service, kernel, session, other
            $table->string('name', 160);
            $table->float('share');          // % of the whole server's CPU over the minute
            $table->unsignedBigInteger('rss')->default(0);
            $table->unsignedInteger('count')->default(0);
            $table->index(['kind', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('process_samples');
    }
};
