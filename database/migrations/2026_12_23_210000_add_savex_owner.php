<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who owned the server when something was done: a new owner is not shown what the one before deleted. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['savex_jobs', 'savex_kept'] as $table) {
            if (Schema::hasColumn($table, 'owner_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $columns): void {
                $columns->unsignedInteger('owner_id')->nullable()->after('server_id');
            });
            // What is there already was done for the present owner, as far as anybody can tell.
            foreach (DB::table($table)->distinct()->pluck('server_id') as $server) {
                DB::table($table)->where('server_id', $server)->update(['owner_id' => DB::table('servers')->where('id', $server)->value('owner_id')]);
            }
        }
    }

    public function down(): void
    {
        foreach (['savex_jobs', 'savex_kept'] as $table) {
            if (Schema::hasColumn($table, 'owner_id')) {
                Schema::table($table, function (Blueprint $columns): void {
                    $columns->dropColumn('owner_id');
                });
            }
        }
    }
};
