<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cartorial_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_subsystem_account_id')->constrained('user_subsystem_accounts')->cascadeOnDelete();
            $table->unsignedInteger('tipo');
            $table->date('data_vencimiento')->nullable();
            $table->string('archivo_path');
            $table->string('estado', 20)->default('pendiente');
            $table->json('respuesta')->nullable();
            $table->unsignedInteger('intentos')->default(0);
            $table->timestamps();

            $table->index(['estado', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cartorial_documentos');
    }
};
