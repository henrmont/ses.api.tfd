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

        Schema::create('escorts', function (Blueprint $table) use ($storageDatabase) {
            $table->id();
            $table->string('cns')->unique();

            // Em PostgreSQL, databases distintos não suportam FK física cross-database.
            // Mantemos o índice para performance e referência documental ao banco de storage.
            $table->unsignedBigInteger('file_cns_id')
                ->nullable()
                ->index()
                ->comment("Referência lógica a {$storageDatabase}.public.archives(id)");

            $table->string('document')->unique();

            $table->unsignedBigInteger('file_document_id')
                ->nullable()
                ->index()
                ->comment("Referência lógica a {$storageDatabase}.public.archives(id)");

            $table->string('name');
            $table->string('relation')->nullable();
            $table->timestamp('birth_date')->nullable();
            $table->string('gender')->nullable();
            $table->boolean('is_same_address')->default(false);
            $table->string('cep');
            $table->string('address');

            $table->unsignedBigInteger('file_address_id')
                ->nullable()
                ->index()
                ->comment("Referência lógica a {$storageDatabase}.public.archives(id)");

            $table->string('number');
            $table->string('complement')->nullable();
            $table->string('neighborhood');
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('escorts');
    }
};