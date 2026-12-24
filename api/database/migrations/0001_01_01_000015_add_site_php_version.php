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
            // e.g. 8.3; null: the server's default PHP-FPM.
            $table->string('php_version', 5)->nullable()->after('auth_file');
        });
        foreach (DB::table('sites')->where('type', 'custom')->get(['id', 'nginx_config']) as $site) {
            $text = preg_replace('/#.*$/m', '', (string) $site->nginx_config);
            if (preg_match('#fastcgi_pass\s+unix:(?:/var)?/run/php/php(\d\.\d)-fpm\.sock#', $text, $m)) {
                DB::table('sites')->where('id', $site->id)->update(['php_version' => $m[1]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('php_version'));
    }
};
