<?php

namespace App\Console\Commands;

use App\Models\Ingreso;
use App\Models\UserSubsystemAccount;
use App\Services\Ingresos\CartorialDocumentosService;
use App\Services\Subsystems\AdagioService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SendCartorialDocumentsCommand extends Command
{
    protected $signature = 'ingresos:enviar-documentos
                            {ingreso : Id ou UUID do ingresso}
                            {--force : Reenfileira também os documentos que já estão pendentes}
                            {--dry-run : Lista os documentos que seriam enviados sem enfileirar nada}';

    protected $description = 'Envia ao Cartorial os documentos classificados de um ingresso já registrado';

    public function handle(CartorialDocumentosService $documentosService, AdagioService $adagio): int
    {
        $ingreso = $this->buscarIngreso((string) $this->argument('ingreso'));

        if (! $ingreso instanceof Ingreso) {
            $this->components->error('Ingresso não encontrado.');

            return self::FAILURE;
        }

        $cuenta = UserSubsystemAccount::query()
            ->with('subsystem')
            ->where('gestor_user_id', $ingreso->gestor_user_id)
            ->whereHas('subsystem', fn ($query) => $query->where('slug', 'adagio'))
            ->first();

        if (! $cuenta instanceof UserSubsystemAccount) {
            $this->components->error('O ingresso não tem uma conta do Adagio associada.');

            return self::FAILURE;
        }

        $documentos = $documentosService->desdeManifiesto((array) $ingreso->documentos);

        if ($documentos === []) {
            $this->components->warn('O ingresso não tem documentos classificados para enviar.');

            return self::SUCCESS;
        }

        $idCartorialDado = $adagio->resolverIdCartorialDado($cuenta);

        if (blank($idCartorialDado)) {
            $this->components->error('A conta do Adagio ainda não tem id_cartorial_dado; o envio não pode começar.');

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Ingresso %s · usuário %s · cartorial %s · %d documento(s)',
            $ingreso->candidatura_id,
            $cuenta->external_account_id ?? '(sem id)',
            $idCartorialDado,
            count($documentos),
        ));

        if ($this->option('dry-run')) {
            $this->table(
                ['tipo', 'arquivo', 'vencimento'],
                array_map(fn (array $documento): array => [
                    $documento['tipo'],
                    $documento['archivo_path'],
                    $documento['data_vencimiento'] ?? '—',
                ], $documentos),
            );

            return self::SUCCESS;
        }

        $resultado = $documentosService->encolar($cuenta, $documentos, (bool) $this->option('force'));

        $this->components->info(sprintf(
            'Criados %d, enfileirados %d, omitidos %d.',
            $resultado['creados'],
            $resultado['encolados'],
            $resultado['omitidos'],
        ));

        return self::SUCCESS;
    }

    private function buscarIngreso(string $referencia): ?Ingreso
    {
        $query = Ingreso::query();

        return Str::isUuid($referencia)
            ? $query->where('uuid', $referencia)->first()
            : $query->whereKey($referencia)->first();
    }
}
