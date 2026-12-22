<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Both tables are a cache of what is on the server. Rows are keyed by server uuid, not id,
// because the panel only reports the uuid once a server is deleted.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quarry_servers', function (Blueprint $table): void {
            $table->uuid('server_uuid')->primary();
            $table->unsignedInteger('egg_id');
            $table->string('software', 32)->nullable();
            $table->string('minecraft', 32)->nullable();
            $table->boolean('manual')->default(false);
            $table->timestamps();
        });

        Schema::create('quarry_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_uuid');
            // Linux tells "Map.jar" from "map.jar" and the database collation does not.
            $table->char('path_hash', 40);
            $table->text('path');
            $table->unsignedBigInteger('size');
            $table->string('modified', 40);
            $table->string('status', 16);
            $table->char('sha512', 128)->nullable();
            $table->string('source', 16)->nullable();
            $table->string('project_id', 64)->nullable();
            $table->string('version_id', 64)->nullable();
            $table->string('title')->nullable();
            $table->string('version')->nullable();
            $table->text('icon_url')->nullable();
            $table->timestamps();
            $table->unique(['server_uuid', 'path_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quarry_files');
        Schema::dropIfExists('quarry_servers');
    }
};
