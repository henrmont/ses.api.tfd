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
        Schema::create('cost_assistance_dailies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cost_assistance_id')
                ->constrained('cost_assistances')
                ->cascadeOnDelete();
            $table->foreignId('daily_cost_id');
            $table->integer('amount');
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cost_assistance_dailies');
    }
};