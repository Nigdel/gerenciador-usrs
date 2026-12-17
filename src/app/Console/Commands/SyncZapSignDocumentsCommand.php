<?php

namespace App\Console\Commands;

use App\Jobs\SyncZapSignDocument;
use App\Models\ZapSignDocument;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Respaldo por si el webhook no llega (o el gestor no es accesible desde
 * internet): despacha la sincronización de cada documento al que
 * todavía no se le bajó el PDF firmado. El job decide si hay algo que
 * descargar en cada caso.
 */
#[Signature('zapsign:sync')]
#[Description('Despacha la sincronización de los documentos de ZapSign pendientes de descarga')]
class SyncZapSignDocumentsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $despachados = 0;

        ZapSignDocument::sinDescargar()
            ->orderBy('id')
            ->chunkById(100, function ($documentos) use (&$despachados) {
                foreach ($documentos as $documento) {
                    SyncZapSignDocument::dispatch($documento->token);
                    $despachados++;
                }
            });

        $this->components->info("Foram despachados {$despachados} documentos para sincronizar.");

        return self::SUCCESS;
    }
}
