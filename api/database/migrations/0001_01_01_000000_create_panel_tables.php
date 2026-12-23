<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        // Sites this panel created. The nginx file is generated from these columns
        // by the root helper, so this table is the source of truth for them.
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('domain')->unique();
            $table->json('aliases')->nullable();
            $table->string('type', 16)->default('static'); // static | php | proxy
            $table->unsignedInteger('proxy_port')->nullable();
            $table->boolean('spa')->default(false);
            $table->boolean('ssl')->default(false);
            $table->string('cert_name')->nullable();
            $table->boolean('force_https')->default(true);
            $table->unsignedInteger('max_body_mb')->default(64);
            $table->boolean('enabled')->default(true);
            $table->text('notes')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // Every privileged action, who did it and whether the server accepted it.
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('action');
            $table->string('subject')->nullable();
            $table->boolean('success')->default(true);
            $table->text('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('admins');
    }
};
