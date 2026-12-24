<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // /etc/nginx/.htpasswd-<name> guarding the site, or null for none.
            $table->string('auth_file', 200)->nullable()->after('max_body_mb');
        });
        // Imported sites that already ask for a password: read the file from their config.
        foreach (DB::table('sites')->where('type', 'custom')->get(['id', 'nginx_config']) as $site) {
            $text = preg_replace('/#.*$/m', '', (string) $site->nginx_config);
            if (preg_match('/auth_basic_user_file\s+["\']?([^;"\'\s]+)/', $text, $m)) {
                DB::table('sites')->where('id', $site->id)->update(['auth_file' => $m[1]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('auth_file'));
    }
};
