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
        $authDatabase = config('database.connections.auth.database', 'ses.auth');

        Schema::create('professionals', function (Blueprint $table) use ($authDatabase) {
            $table->id();

            // Em PostgreSQL, databases distintos (ses.tfd vs ses.auth) não suportam FK física cross-database.
            // Mantemos o índice para performance e referência documental ao banco de auth.
            $table->unsignedBigInteger('user_id')
                ->index()
                ->comment("Referência lógica a {$authDatabase}.public.users(id)");

            $table->string('name');
            $table->string('cns');
            $table->string('registration');
            $table->string('professional_register')->nullable();
            $table->string('cbo')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('professionals');
    }
};