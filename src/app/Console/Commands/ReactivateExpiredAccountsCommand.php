<?php

namespace App\Console\Commands;

use App\Services\AccountReactivationService;
use Illuminate\Console\Command;

class ReactivateExpiredAccountsCommand extends Command
{
    protected $signature = 'accounts:reactivate-expired
                            {--dry-run : Lista as contas que seriam reativadas sem alterar nada}';

    protected $description = 'Reativa as contas suspensas cuja suspensão já venceu (fin_suspension <= agora)';

    public function handle(AccountReactivationService $service): int
    {
        if ($this->option('dry-run')) {
            $cuentas = $service->cuentasVencidas();

            if ($cuentas->isEmpty()) {
                $this->components->info('Não há contas suspensas com a suspensão vencida.');

                return self::SUCCESS;
            }

            $this->components->info("Contas a reativar: {$cuentas->count()}");

            $cuentas->each(function ($cuenta): void {
                $this->components->twoColumnDetail(
                    $cuenta->subsystem?->slug ?? '(desconhecido)',
                    sprintf(
                        '%s · %s',
                        $cuenta->credencial_usuario,
                        $cuenta->fin_suspension?->format('Y-m-d H:i') ?? 'sem data',
                    ),
                );
            });

            return self::SUCCESS;
        }

        $resultados = $service->reactivarVencidas();

        if ($resultados->isEmpty()) {
            $this->components->info('Não há contas suspensas com a suspensão vencida.');

            return self::SUCCESS;
        }

        $fallos = $resultados->where('exito', false);

        $resultados->each(function (array $resultado): void {
            $this->line(sprintf(
                '%s %s — %s',
                $resultado['exito'] ? '<fg=green>✓</>' : '<fg=red>✗</>',
                $resultado['subsistema'],
                $resultado['mensaje'],
            ));
        });

        $this->components->info(sprintf(
            'Reativadas %d de %d contas.',
            $resultados->count() - $fallos->count(),
            $resultados->count(),
        ));

        // Un fallo puntual en un subsistema no debe dejar el resto sin hacer:
        // el scheduler vuelve a intentarlo en la próxima pasada.
        return $fallos->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
