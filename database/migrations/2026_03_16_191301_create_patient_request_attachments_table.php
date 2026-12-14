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
        $storageDatabase = config('database.connections.storage.database', 'ses.storage');

        Schema::create('patient_request_attachments', function (Blueprint $table) use ($storageDatabase) {
            $table->id();
            $table->foreignId('patient_request_id')
                ->constrained('patient_requests')
                ->cascadeOnDelete();

            // Em PostgreSQL, databases distintos não suportam FK física cross-database.
            // Mantemos o índice para performance e referência documental ao banco de storage.
            $table->unsignedBigInteger('archive_id')
                ->nullable()
                ->index()
                ->comment("Referência lógica a {$storageDatabase}.public.archives(id)");

            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patient_request_attachments');
    }
};