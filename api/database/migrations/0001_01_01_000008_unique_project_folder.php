<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A project is its folder: Detect matches by folder, so renaming a project no longer
 * makes Detect create a second one. Projects that already share a folder are merged
 * into the one with the most sites (the one that was renamed and used), then the
 * folder becomes unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupes = DB::table('projects')->whereNotNull('folder')->select('folder')
            ->groupBy('folder')->havingRaw('count(*) > 1')->pluck('folder');
        foreach ($dupes as $folder) {
            $projects = DB::table('projects')->where('folder', $folder)->get()
                ->sortByDesc(fn ($p) => [DB::table('sites')->where('project_id', $p->id)->count(), $p->updated_at])->values();
            $keep = $projects->shift();
            foreach ($projects as $p) {
                DB::table('sites')->where('project_id', $p->id)->update(['project_id' => $keep->id]);
                DB::table('projects')->where('id', $p->id)->delete();
            }
        }

        Schema::table('projects', fn (Blueprint $table) => $table->unique('folder'));
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropUnique(['folder']));
    }
};
