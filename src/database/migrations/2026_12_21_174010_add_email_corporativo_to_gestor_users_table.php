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
        Schema::table('gestor_users', function (Blueprint $table) {
            // Nullable y sin backfill: los registros existentes quedan con
            // NULL hasta que el aprovisionamiento lo determine. En MySQL el
            // índice único admite múltiples NULL, así que no hace falta
            // índice parcial.
            $table->string('email_corporativo')->nullable()->after('email_personal');
            $table->unique('email_corporativo');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gestor_users', function (Blueprint $table) {
            $table->dropUnique(['email_corporativo']);
            $table->dropColumn('email_corporativo');
        });
    }
};
