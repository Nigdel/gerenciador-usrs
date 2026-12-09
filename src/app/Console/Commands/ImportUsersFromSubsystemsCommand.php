<?php

namespace App\Console\Commands;

use App\Services\Import\UserImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('users:import-remote {--dry-run} {--incluir-inactivos-glpi} {--subsystem=*} {--outdir=}')]
#[Description('Importa contas existentes de GLPI/EntraID/SambaAD/Chatwoot/Email/Slack criando um gestor por usuário ativo do GLPI e associando suas contas remotas')]
class ImportUsersFromSubsystemsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(UserImportService $importador): int
    {
        $this->components->info($this->option('dry-run')
            ? 'Importação remota em modo DRY-RUN (não grava no banco de dados).'
            : 'Importação remota de contas.');

        $opciones = [
            'dry_run' => $this->option('dry-run'),
            'incluir_inactivos_glpi' => $this->option('incluir-inactivos-glpi'),
            'subsistemas' => array_filter((array) $this->option('subsystem')),
        ];

        $reporte = $importador->importar($opciones);

        // Backfill: por los usuarios activos de GLPI sin CPF, buscar en Adagio
        // por email (username@dominio) y escribir el CPF en el comentario del
        // usuario de GLPI, para que el import pueda correlacionarlos.
        $reporteRellenos = $this->option('dry-run')
            ? $importador->rellenarCpfs(['dry_run' => true])
            : $importador->rellenarCpfs();

        $this->newLine();
        $this->components->info('Backfill CPF: '.(int) $reporteRellenos['procesados'].' usuários sem CPF processados · '.count($reporteRellenos['rellenados']).' rellenados · '.count($reporteRellenos['fallos']).' fallos.');

        // Resumen en pantalla.
        $this->newLine();
        $this->components->twoColumnDetail('Usuários GLPI percorridos', (string) $reporte['resumen']['glpi_recorridos']);
        $this->components->twoColumnDetail('Gestores criados / atualizados', $reporte['resumen']['gestores_creados'].' / '.$reporte['resumen']['gestores_actualizados']);
        $this->components->twoColumnDetail('Contas criadas / atualizadas', $reporte['resumen']['cuentas_creadas'].' / '.$reporte['resumen']['cuentas_actualizadas']);
        $this->components->twoColumnDetail('Usuários GLPI sem CPF', (string) $reporte['resumen']['glpi_sin_cpf']);

        foreach ($reporte['resumen']['remotas_por_subsistema'] as $slug => $cantidad) {
            $this->components->twoColumnDetail("Contas remotas listadas ({$slug})", (string) $cantidad);
        }

        $this->newLine();
        $this->components->info('Conflitos: '.count($reporte['conflictos']).' · Ausentes: '.count($reporte['faltantes']).' · Órfãos: '.count($reporte['huerfanos']));

        $archivos = $this->escribirCsv($reporte, (string) ($this->option('outdir') ?? ''));

        foreach ($archivos as $archivo) {
            $this->components->twoColumnDetail(basename($archivo), $archivo);
        }

        if ($reporte['conflictos'] !== []) {
            $this->newLine();
            $this->table(['Tipo', 'Detalhe', 'Mensagem'], $reporte['conflictos']);
        }

        return self::SUCCESS;
    }

    /**
     * Escribe los reportes como CSV debajo de storage/app/import/<timestamp>/.
     *
     * @param  array{conflictos: list<array<string, string>>, faltantes: list<array<string, string>>, huerfanos: list<array<string, ?string>>}  $reporte
     * @return list<string>
     */
    private function escribirCsv(array $reporte, string $outdirConfig): array
    {
        $outdir = rtrim($outdirConfig !== '' ? $outdirConfig : storage_path('app/import/'.now()->format('YmdHis')), '/');

        if (! is_dir($outdir) && ! @mkdir($outdir, 0775, true) && ! is_dir($outdir)) {
            $this->components->warn("Não foi possível criar o diretório de relatórios '{$outdir}'");

            return [];
        }

        $archivos = [];

        foreach (['conflictos', 'faltantes', 'huerfanos'] as $nombre) {
            $filas = $reporte[$nombre];

            if ($filas === []) {
                continue;
            }

            $ruta = $outdir.'/'.$nombre.'.csv';
            $manejador = fopen($ruta, 'w');

            if ($manejador === false) {
                $this->components->warn("Não foi possível abrir '{$ruta}' para escrita");

                continue;
            }

            fputcsv($manejador, array_keys($filas[0]));

            foreach ($filas as $fila) {
                fputcsv($manejador, $fila);
            }

            fclose($manejador);
            $archivos[] = $ruta;
        }

        return $archivos;
    }
}
