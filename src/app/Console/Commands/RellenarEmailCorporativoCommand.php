<?php

namespace App\Console\Commands;

use App\Models\GestorUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Relleno único de los gestores anteriores a la columna
 * `email_corporativo`: en esas cuentas el email guardado como pessoal
 * es, de hecho, el corporativo (así quedó al reutilizar el email del
 * propietario de Adagio). Copia solo donde el corporativo está nulo,
 * normalizando a minúsculas; nunca sobrescribe un corporativo ya
 * determinado. Idempotente: una segunda pasada no encuentra nada.
 */
#[Signature('gestor-users:rellenar-email-corporativo {--dry-run : Apenas mostra o que seria feito, sem salvar}')]
#[Description('Preenche email_corporativo a partir do email_pessoal dos gestores antigos')]
class RellenarEmailCorporativoCommand extends Command
{
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $actualizados = 0;
        $omitidosDuplicado = 0;
        $fueraDeDominio = 0;
        $ocupados = GestorUser::query()
            ->whereNotNull('email_corporativo')
            ->pluck('email_corporativo')
            ->map(fn ($email): string => mb_strtolower(trim((string) $email)))
            ->all();

        $candidatos = GestorUser::query()
            ->whereNull('email_corporativo')
            ->whereNotNull('email_personal')
            ->where('email_personal', '<>', '')
            ->orderBy('id')
            ->get();

        foreach ($candidatos as $gestor) {
            $corporativo = mb_strtolower(trim((string) $gestor->email_personal));

            if (in_array($corporativo, $ocupados, true)) {
                $omitidosDuplicado++;

                continue;
            }

            $ocupados[] = $corporativo;
            $actualizados++;

            $dominio = (string) strrchr($corporativo, '@');
            if (! in_array($dominio, array_map(
                static fn (string $permitido): string => '@'.$permitido,
                config('gestor.dominios_corporativos_permitidos', []),
            ), true)) {
                $fueraDeDominio++;
            }

            if (! $dryRun) {
                $gestor->forceFill(['email_corporativo' => $corporativo])->save();
            }
        }

        $this->info($dryRun
            ? "Simulação concluída: {$actualizados} usuário(s) seriam atualizados, {$omitidosDuplicado} omitido(s) por duplicidade."
            : "Foram processados {$candidatos->count()} usuário(s): {$actualizados} atualizado(s), {$omitidosDuplicado} omitido(s) por duplicidade.");

        if ($fueraDeDominio > 0) {
            $this->warn("{$fueraDeDominio} email(s) pessoal(is) estão fora dos domínios corporativos permitidos; foram mantidos como corporativo por serem registros antigos.");
        }

        return self::SUCCESS;
    }
}
