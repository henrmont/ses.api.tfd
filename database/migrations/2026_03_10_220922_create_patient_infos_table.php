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
        $storageDatabase = config('database.connections.storage.database', 'ses.storage');

        Schema::create('patient_infos', function (Blueprint $table) use ($coreDatabase, $storageDatabase) {
            $table->id();

            // Em PostgreSQL, databases distintos não suportam FK física cross-database.
            // Mantemos o índice para performance e referência documental ao banco core e storage.
            $table->unsignedBigInteger('patient_id')
                ->index()
                ->comment("Referência lógica a {$coreDatabase}.public.patients(id)");

            $table->string('observation')->nullable();
            $table->integer('control_number')->nullable();
            $table->string('sigadoc')->nullable();

            $table->unsignedBigInteger('file_sigadoc_id')
                ->nullable()
                ->index()
                ->comment("Referência lógica a {$storageDatabase}.public.archives(id)");

            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patient_infos');
    }
};