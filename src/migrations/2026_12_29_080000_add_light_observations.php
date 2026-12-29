<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ll_extra_detectors', function (Blueprint $table) {
            $table->unsignedInteger('config_id');
            $table->unsignedInteger('sensor_id');
            $table->primary(['config_id', 'sensor_id']);
            $table->foreign('config_id')->references('id')->on('ll_configs')->cascadeOnDelete();
            $table->foreign('sensor_id')->references('id')->on('sensors')->cascadeOnDelete();
        });
        Schema::create('ll_observations', function (Blueprint $table) {
            $table->unsignedInteger('sensor_id')->primary();
            $table->boolean('present')->nullable();
            $table->double('lux')->nullable();
            $table->foreign('sensor_id')->references('id')->on('sensors')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ll_extra_detectors');
        Schema::dropIfExists('ll_observations');
    }
};
