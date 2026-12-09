<?php

namespace App\Console\Commands;

use App\Enums\SubsystemAccountStatus;
use App\Models\AccountDiscrepancy;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Services\SubsystemServiceRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('accounts:reconcile {--dry-run}')]
#[Description('Reconciliar contas de operações pendentes ou com erro')]
class AccountsReconcileCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Load all relevant user subsystem accounts
        $cuentas = UserSubsystemAccount::query()
            ->whereIn('estado', [
                SubsystemAccountStatus::Activo,
                SubsystemAccountStatus::Suspendido,
                SubsystemAccountStatus::Deshabilitado,
            ])
            ->with('subsystem')
            ->get();

        if ($cuentas->isEmpty()) {
            $this->components->info('Não há contas para conciliar.');

            return self::SUCCESS;
        }

        $dryRun = $this->option('dry-run');
        $discrepancias = [];
        $procesadas = 0;

        foreach ($cuentas as $cuenta) {
            $procesadas++;
            $subsystem = $cuenta->subsystem;
            if (! $subsystem instanceof Subsystem) {
                $this->components->warn("A conta {$cuenta->id} não tem um subsistema válido.");

                continue;
            }

            // Resolve the service class based on subsystem slug
            try {
                $service = app(SubsystemServiceRegistry::class)->resolve($subsystem->slug);
            } catch (Throwable $e) {
                $this->components->warn("Subsistema desconhecido ou sem driver: {$subsystem->slug}");

                continue;
            }

            if (! method_exists($service, 'getUserStatus')) {
                $this->components->warn("O driver de {$subsystem->slug} não pode recuperar o estado remoto; a conta {$cuenta->id} é omitida.");

                continue;
            }

            // Los drivers que no pueden verificar el estado remoto (Chatwoot no
            // tiene estados de suspensión o deshabilitado: desactivar es
            // quitarle el acceso al agente) no se concilian: su "estado
            // remoto" no es comparable con el local y todo se reportaría como
            // discrepancia.
            if (! $service->verificaEstadoRemoto()) {
                $this->components->warn("O subsistema {$subsystem->slug} não permite verificar o estado remoto; a conta {$cuenta->id} é omitida.");

                continue;
            }

            try {
                $resultado = $service->getUserStatus($cuenta);
                if (! $resultado->success || $resultado->estado === null) {
                    $this->components->warn("Não foi possível determinar o estado remoto da conta {$cuenta->id}.");

                    continue;
                }
                $estadoRemoto = $resultado->estado;
            } catch (Throwable $e) {
                $this->components->error("Erro ao obter o estado de {$cuenta->id}: {$e->getMessage()}");

                continue;
            }

            $estadoLocal = $cuenta->estado;
            if ($estadoRemoto !== $estadoLocal->value) {
                $discrepancias[] = [
                    'cuenta' => $cuenta,
                    'local' => $estadoLocal->value,
                    'remoto' => $estadoRemoto,
                    'subsystem' => $subsystem->slug,
                ];

                if (! $dryRun) {
                    AccountDiscrepancy::updateOrCreate(
                        [
                            'user_subsystem_account_id' => $cuenta->id,
                        ],
                        [
                            'subsystem' => $subsystem->slug,
                            'estado_local' => $estadoLocal->value,
                            'remote_estado' => $estadoRemoto,
                            'detectada_at' => now(),
                        ]
                    );
                }
            }
        }

        $this->components->info("Foram processadas {$procesadas} contas.");
        $this->components->info('Foram detectadas '.count($discrepancias).' discrepâncias.');

        if (! $dryRun && count($discrepancias) > 0) {
            foreach ($discrepancias as $d) {
                $this->components->twoColumnDetail(
                    "Conta {$d['cuenta']->id} ({$d['subsystem']})",
                    "Local: {$d['local']} → Remoto: {$d['remoto']}"
                );
            }
        }
    }
}
