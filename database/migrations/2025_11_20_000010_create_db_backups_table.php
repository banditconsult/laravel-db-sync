<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('db_sync_backups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('connection');
            $table->string('file_path');
            $table->unsignedBigInteger('file_size')->default(0);
            $table->json('tables')->nullable();
            $table->string('type')->default('manual');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('db_sync_backups');
    }
};
