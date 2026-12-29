<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ll_parameter_sync', function (Blueprint $table) {
            $table->unsignedInteger('config_id');
            $table->string('parameter', 32);
            $table->primary(['config_id', 'parameter']);
            $table->foreign('config_id')->references('id')->on('ll_configs')->cascadeOnDelete();
            $table->unsignedTinyInteger('desired');
            $table->unsignedTinyInteger('reported')->nullable();
            $table->boolean('acknowledged')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('status', 20);
            $table->dateTime('retry_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ll_parameter_sync');
    }
};
