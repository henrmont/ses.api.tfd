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
        $datasusDatabase = env('FDW_DATASUS_TEST_DB', env('FDW_DATASUS_DATABASE', 'ses.datasus'));

        Schema::create('reports', function (Blueprint $table) use ($coreDatabase, $datasusDatabase) {
            $table->id();

            // Em PostgreSQL, databases distintos não suportam FK física cross-database.
            // Mantemos o índice para performance e referência documental ao banco core.
            $table->unsignedBigInteger('patient_care_id')
                ->index()
                ->comment("Referência lógica a {$coreDatabase}.public.patient_cares(id)");

            $table->string('protocol');

            // Referência lógica ao banco datasus (FDW), sem FK física.
            $table->unsignedBigInteger('cid_id')
                ->index()
                ->comment("Referência lógica a {$datasusDatabase}.public.cids(id)");

            $table->string('specialty')->nullable();
            $table->boolean('lawsuit')->default(false);
            $table->text('diagnosis');
            $table->boolean('is_editable')->default(true);
            $table->boolean('is_export')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};