<?php

namespace App\Console\Commands;

use App\Enums\SubsystemAccountStatus;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\AdagioService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Para cada cuenta de Adagio (excepto las borradas), consulta al
 * propietario en Adagio y deja en configuracion_adicional si tiene
 * cartorial (id_cartorial_dado/tem_cartorial), vía
 * AdagioService::sincronizarCartorial(). Con --dry-run consulta igual
 * pero no graba nada.
 */
#[Signature('adagio:sincronizar-cartorial {--dry-run : Consulta o Adagio e mostra o resultado sem gravar nada}')]
#[Description('Sincroniza o cartorial de todas as contas do Adagio em configuracion_adicional')]
class SincronizarCartorialAdagioCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AdagioService $adagio): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $query = UserSubsystemAccount::query()
            ->with(['subsystem', 'user'])
            ->whereHas('subsystem', fn ($consulta) => $consulta->where('slug', 'adagio'))
            ->whereIn('estado', [
                SubsystemAccountStatus::Activo->value,
                SubsystemAccountStatus::Pendiente->value,
                SubsystemAccountStatus::Suspendido->value,
                SubsystemAccountStatus::Deshabilitado->value,
            ]);

        $filas = [];
        $procesadas = 0;
        $conCartorial = 0;
        $sinCartorial = 0;
        $actualizadas = 0;
        $errores = 0;

        $query->chunkById(100, function ($cuentas) use ($adagio, $dryRun, &$filas, &$procesadas, &$conCartorial, &$sinCartorial, &$actualizadas, &$errores) {
            foreach ($cuentas as $cuenta) {
                $procesadas++;
                $configuracionPrevia = $cuenta->configuracion_adicional ?? [];

                try {
                    $idCartorialDado = $adagio->sincronizarCartorial($cuenta, persistir: ! $dryRun);
                } catch (Throwable $exception) {
                    $errores++;
                    $filas[] = [$cuenta->id, $cuenta->user?->nombre_completo ?? '—', '—', 'erro: '.$exception->getMessage()];

                    continue;
                }

                // Laxa: el reordenamiento de claves del JSON no es un cambio.
                $cambio = ($cuenta->configuracion_adicional ?? []) != $configuracionPrevia;

                if ($cambio) {
                    $actualizadas++;
                }

                if ($idCartorialDado !== null) {
                    $conCartorial++;
                } else {
                    $sinCartorial++;
                }

                $filas[] = [
                    $cuenta->id,
                    $cuenta->user?->nombre_completo ?? '—',
                    $idCartorialDado ?? '—',
                    $dryRun
                        ? ($cambio ? 'seria atualizada' : 'sem mudanças')
                        : ($cambio ? 'atualizada' : 'sem mudanças'),
                ];
            }
        });

        if ($procesadas === 0) {
            $this->components->info('Não há contas do Adagio para sincronizar.');

            return self::SUCCESS;
        }

        $this->table(['conta', 'usuário', 'id_cartorial_dado', 'cartorial'], $filas);

        $this->components->info(sprintf(
            'Foram processadas %d contas: %d com cartorial, %d sem cartorial, %d %s, %d erro(s).',
            $procesadas,
            $conCartorial,
            $sinCartorial,
            $actualizadas,
            $dryRun ? 'seriam atualizadas' : 'atualizadas',
            $errores,
        ));

        return self::SUCCESS;
    }
}
