<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El termo que originó el envío a ZapSign, cuando lo hay.
 *
 * No todo documento de ZapSign nace de un termo (también se puede crear
 * por la API directamente); pero cuando sí, este vínculo es el que le
 * permite al job de sincronización guardar el PDF firmado como el
 * `pdf_firmado` del termo en cuanto ZapSign lo declara firmado del todo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zap_sign_documents', function (Blueprint $table) {
            $table->foreignId('termo_id')
                ->nullable()
                ->after('id')
                ->constrained('termos')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('zap_sign_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('termo_id');
        });
    }
};
