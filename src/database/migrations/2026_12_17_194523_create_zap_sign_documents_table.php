<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos enviados a firmar a ZapSign.
 *
 * ZapSign no es un subsistema de usuarios: el documento no cuelga de un
 * gestor ni de una cuenta, es un PDF que se manda a firmar y cuyo firmado
 * se recupera. Por eso la tabla es mínima: el token de ZapSign, el estado
 * y los firmantes tal como los devuelve su API, y la ruta del PDF firmado
 * ya descargado al disco privado (el enlace de ZapSign caduca).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zap_sign_documents', function (Blueprint $table) {
            $table->id();

            $table->string('token')->unique();
            $table->string('nombre');
            $table->string('entorno', 20)->default('sandbox');
            $table->string('status', 50)->nullable();
            $table->json('signers')->nullable();

            $table->string('signed_path')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('downloaded_at')->nullable();

            $table->timestamps();

            $table->index('downloaded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zap_sign_documents');
    }
};
