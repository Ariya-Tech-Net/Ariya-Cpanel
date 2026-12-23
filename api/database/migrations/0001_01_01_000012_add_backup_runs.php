<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 20);              // nightly | manual | telegram | before-restore | restore
            $table->string('target')->nullable();       // one project, or null = all
            $table->string('status', 10);               // running | ok | partial | failed
            $table->string('stamp', 20)->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->json('files')->nullable();
            $table->json('errors')->nullable();
            $table->unsignedInteger('uploaded')->default(0);
            $table->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
    }
};
