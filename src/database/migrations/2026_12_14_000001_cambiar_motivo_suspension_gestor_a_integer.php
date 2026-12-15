<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gestor_users', function (Blueprint $table) {
            $table->integer('motivo_suspension_gestor')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('gestor_users', function (Blueprint $table) {
            $table->text('motivo_suspension_gestor')->nullable()->change();
        });
    }
};
