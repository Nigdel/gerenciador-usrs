<?php

namespace App\Console\Commands;

use App\Enums\SubsystemAccountStatus;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\GlpiMediosService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Para cada cuenta de GLPI (excepto las borradas), consulta los medios
 * atribuidos al usuario en GLPI y los deja en configuracion_adicional
 * (`medios`/`tem_meios`), vía GlpiMediosService::sincronizarMedios().
 * Si GLPI falla para una cuenta, se conserva lo ya guardado. Con
 * --dry-run consulta igual pero no graba nada.
 */
#[Signature('glpi:sincronizar-medios {--dry-run : Consulta o GLPI e mostra o resultado sem gravar nada}')]
#[Description('Sincroniza os meios de todas as contas do GLPI em configuracion_adicional')]
class SincronizarMediosGlpiCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(GlpiMediosService $mediosGlpi): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $query = UserSubsystemAccount::query()
            ->with(['subsystem', 'user'])
            ->whereHas('subsystem', fn ($consulta) => $consulta->where('slug', 'glpi'))
            ->whereIn('estado', [
                SubsystemAccountStatus::Activo->value,
                SubsystemAccountStatus::Pendiente->value,
                SubsystemAccountStatus::Suspendido->value,
                SubsystemAccountStatus::Deshabilitado->value,
            ]);

        $filas = [];
        $procesadas = 0;
        $conMedios = 0;
        $sinMedios = 0;
        $actualizadas = 0;
        $errores = 0;

        $query->chunkById(100, function ($cuentas) use ($mediosGlpi, $dryRun, &$filas, &$procesadas, &$conMedios, &$sinMedios, &$actualizadas, &$errores) {
            foreach ($cuentas as $cuenta) {
                $procesadas++;
                $configuracionPrevia = $cuenta->configuracion_adicional ?? [];

                try {
                    $medios = $mediosGlpi->sincronizarMedios($cuenta, persistir: ! $dryRun);
                } catch (Throwable $exception) {
                    $errores++;
                    $filas[] = [$cuenta->id, $cuenta->user?->nombre_completo ?? '—', '—', 'erro: '.$exception->getMessage()];

                    continue;
                }

                $falloConsulta = $mediosGlpi->falloEnUltimaConsulta();
                // Laxa: el reordenamiento de claves del JSON no es un cambio.
                $cambio = ($cuenta->configuracion_adicional ?? []) != $configuracionPrevia;

                if ($falloConsulta) {
                    $errores++;
                } elseif ($cambio) {
                    $actualizadas++;
                }

                if ($medios !== []) {
                    $conMedios++;
                } else {
                    $sinMedios++;
                }

                $filas[] = [
                    $cuenta->id,
                    $cuenta->user?->nombre_completo ?? '—',
                    count($medios),
                    $falloConsulta
                        ? 'erro ao consultar'
                        : ($cambio ? ($dryRun ? 'seria atualizada' : 'atualizada') : 'sem mudanças'),
                ];
            }
        });

        if ($procesadas === 0) {
            $this->components->info('Não há contas do GLPI para sincronizar.');

            return self::SUCCESS;
        }

        $this->table(['conta', 'usuário', 'meios', 'configuracion_adicional'], $filas);

        $this->components->info(sprintf(
            'Foram processadas %d contas: %d com meios, %d sem meios, %d %s, %d erro(s).',
            $procesadas,
            $conMedios,
            $sinMedios,
            $actualizadas,
            $dryRun ? 'seriam atualizadas' : 'atualizadas',
            $errores,
        ));

        return self::SUCCESS;
    }
}
