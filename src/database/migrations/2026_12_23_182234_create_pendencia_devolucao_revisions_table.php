<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Marca de «pareo revisado» de una pendencia de devolução: quién la
     * revisó y con qué documentos del cartorial delante (firma). Si los
     * documentos cambian, la firma cambia y la pendencia vuelve a salir.
     */
    public function up(): void
    {
        Schema::create('pendencia_devolucao_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gestor_user_id')->constrained('gestor_users')->cascadeOnDelete();
            $table->string('clave', 191);
            $table->string('firma_documentos', 64);
            $table->string('accion', 30);
            $table->foreignId('revisado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Nombre corto a propósito: el automático supera los 64
            // caracteres que MySQL acepta para nombres de índice.
            $table->unique(['gestor_user_id', 'clave', 'firma_documentos'], 'pend_devol_revisao_unica');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pendencia_devolucao_revisions');
    }
};
