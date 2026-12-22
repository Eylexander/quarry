<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quarry_packs', function (Blueprint $table): void {
            $table->uuid('server_uuid')->primary();
            $table->string('project_id', 64)->nullable();
            $table->string('version_id', 64)->nullable();
            $table->string('title')->nullable();
            $table->string('version')->nullable();
            $table->text('icon_url')->nullable();
            $table->json('files')->nullable();
            $table->json('plan')->nullable();
            $table->json('undo')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quarry_packs');
    }
};
