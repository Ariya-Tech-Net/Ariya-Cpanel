<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sites imported from the server's hand-written nginx files keep their own
     * config (type "custom"); the panel stores it and writes it back verbatim.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->longText('nginx_config')->nullable()->after('max_body_mb');
            $table->string('imported_from')->nullable()->after('nginx_config');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['nginx_config', 'imported_from']);
        });
    }
};
