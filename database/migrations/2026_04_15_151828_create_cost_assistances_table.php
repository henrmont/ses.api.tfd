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
        Schema::create('cost_assistances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_request_id')
                ->constrained('patient_requests')
                ->cascadeOnDelete();
            $table->string('name');
            $table->string('type');
            $table->foreignId('passenger_id')->nullable();
            $table->string('bank')->nullable();
            $table->string('agency')->nullable();
            $table->string('account')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cost_assistances');
    }
};