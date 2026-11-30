<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingresos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('candidatura_id')->unique();
            $table->foreignId('gestor_user_id')->nullable()->constrained('gestor_users')->nullOnDelete();
            $table->foreignId('provisioning_operation_id')->nullable()->constrained('provisioning_operations')->nullOnDelete();
            $table->string('glpi_ticket_id')->nullable();
            $table->string('estado');
            $table->text('error')->nullable();
            $table->json('documentos')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingresos');
    }
};
