<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dam_api_key_settings', function (Blueprint $table) {
            $table->unsignedInteger('api_key_id')->primary();
            $table->boolean('all_directories')->default(true);
            $table->boolean('inherit_children')->default(false);
            $table->timestamps();

            $table->foreign('api_key_id')
                ->references('id')->on('api_keys')
                ->cascadeOnDelete();
        });

        Schema::create('dam_directory_api_key', function (Blueprint $table) {
            $table->unsignedBigInteger('directory_id');
            $table->unsignedInteger('api_key_id');
            $table->timestamps();

            $table->primary(['api_key_id', 'directory_id']);

            $table->foreign('directory_id')
                ->references('id')->on('dam_directories')
                ->cascadeOnDelete();

            $table->foreign('api_key_id')
                ->references('id')->on('api_keys')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dam_directory_api_key');
        Schema::dropIfExists('dam_api_key_settings');
    }
};
