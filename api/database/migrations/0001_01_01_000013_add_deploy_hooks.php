<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deploy_hooks', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->unique();          // in the webhook URL
            $table->string('script_id', 12)->unique();     // DeployScripts id (sha1 of the all.sh path)
            $table->string('project');
            $table->string('branch')->default('main');
            $table->text('secret');                         // encrypted
            $table->boolean('enabled')->default(true);
            $table->boolean('pending')->default(false);     // a push arrived while another build ran
            $table->string('promote_url')->nullable();      // the same project's hook on another panel (UAT → prod)
            $table->text('promote_secret')->nullable();     // encrypted
            $table->timestamp('last_at')->nullable();
            $table->string('last_event', 20)->nullable();   // push | promote | ping | manual
            $table->string('last_status', 20)->nullable();  // started | queued | ignored | refused
            $table->string('last_commit', 40)->nullable();
            $table->string('last_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deploy_hooks');
    }
};
