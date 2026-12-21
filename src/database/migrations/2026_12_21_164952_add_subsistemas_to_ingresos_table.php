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
        Schema::table('ingresos', function (Blueprint $table) {
            // NULL: el ZIP no traía el bloque `subsistemas` (comportamiento
            // heredado). Lista (posiblemente vacía): lo que el ATS pidió,
            // ya normalizado; las entradas ignoradas llevan estado/mensaje.
            $table->json('subsistemas')->nullable()->after('documentos');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ingresos', function (Blueprint $table) {
            $table->dropColumn('subsistemas');
        });
    }
};
