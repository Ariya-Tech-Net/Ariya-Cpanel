<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->text('git_url')->nullable()->after('notes');          // encrypted: may hold a token
            $table->string('git_branch', 100)->nullable()->after('git_url');
            $table->string('git_commit', 300)->nullable()->after('git_branch');
            $table->timestamp('git_pulled_at')->nullable()->after('git_commit');
            $table->string('web_dir', 100)->nullable()->after('git_pulled_at');
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn(['git_url', 'git_branch', 'git_commit', 'git_pulled_at', 'web_dir']));
    }
};
