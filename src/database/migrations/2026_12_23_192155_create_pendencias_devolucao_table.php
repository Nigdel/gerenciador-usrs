<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Lista persistida de pendencias de devolução por gestor: cada fila es
     * una pendencia solicitada (generada al cruzar GLPI/cartorial o
     * agregada a mano), por quién y cuándo. Al cerrarse queda como
     * `resuelta` o `eliminada` con su motivo: el historial de adiciones y
     * cierres es la propia tabla, no vistas efímeras.
     */
    public function up(): void
    {
        Schema::create('pendencias_devolucao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gestor_user_id')->constrained('gestor_users')->cascadeOnDelete();
            $table->string('clave', 191);
            $table->string('item_type', 100)->nullable();
            $table->string('item_id', 50)->nullable();
            $table->string('nombre')->nullable();
            $table->string('serial')->nullable();
            $table->string('accion', 30);
            $table->text('motivo')->nullable();
            $table->json('fuentes')->nullable();
            $table->char('documentos_firma', 64)->nullable();
            $table->json('documentos_cartorial')->nullable();
            $table->foreignId('termo_entrega_id')->nullable()->constrained('termos')->nullOnDelete();
            $table->foreignId('termo_devolucao_id')->nullable()->constrained('termos')->nullOnDelete();
            $table->string('origen', 20)->default('generada');
            $table->string('estado', 20)->default('pendiente');
            $table->foreignId('solicitada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('solicitada_at')->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cerrada_at')->nullable();
            $table->text('cierre_motivo')->nullable();
            $table->timestamps();

            $table->index(['gestor_user_id', 'estado']);
            $table->index('clave');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pendencias_devolucao');
    }
};
