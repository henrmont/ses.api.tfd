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
        $coreDatabase = config('database.connections.core.database', 'ses.core');

        Schema::create('patient_care_escorts', function (Blueprint $table) use ($coreDatabase) {
            $table->id();

            // Em PostgreSQL, databases distintos não suportam FK física cross-database.
            // Mantemos o índice para performance e referência documental ao banco core.
            $table->unsignedBigInteger('patient_care_id')
                ->index()
                ->comment("Referência lógica a {$coreDatabase}.public.patient_cares(id)");

            $table->foreignId('escort_id')->constrained('escorts');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patient_care_escorts');
    }
};