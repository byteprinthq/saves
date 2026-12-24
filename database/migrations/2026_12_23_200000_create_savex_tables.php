<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a server's owner chose: the game, or a profile of their own, and the name of the save in a fixed place.
        Schema::create('savex_own', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->string('game', 20)->nullable();
            $table->json('custom')->nullable();
            $table->string('label', 60)->nullable();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('savex_jobs', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('server_id')->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('kind', 12);
            $table->string('save');
            $table->string('status', 12);
            $table->string('step', 12);
            $table->json('steps');
            $table->json('data');
            $table->unsignedTinyInteger('percent')->default(0);
            $table->unsignedInteger('tick')->default(0);
            $table->string('note', 30)->nullable();
            $table->string('detail')->nullable();
            $table->boolean('cancel')->default(false);
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('savex_kept', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('server_id')->index();
            $table->string('kind', 12);
            $table->string('save');
            $table->string('user_name');
            $table->string('folder');
            $table->json('pairs');
            $table->json('setting')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('savex_plans', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('server_id')->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('degree', 12);
            $table->json('rule');
            $table->json('minutes');
            $table->boolean('start')->default(true);
            $table->boolean('on')->default(true);
            $table->timestamp('next_at')->nullable();
            $table->string('last', 30)->nullable();
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['savex_plans', 'savex_kept', 'savex_jobs', 'savex_own'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
