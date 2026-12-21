<?php

namespace App\Jobs;

use App\Enums\IngresoStatus;
use App\Models\GestorUser;
use App\Models\Ingreso;
use App\Models\Subsystem;
use App\Services\Subsystems\GlpiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessIngresoGlpiTicket implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function __construct(public readonly int $ingresoId)
    {
        $this->onQueue('subsistemas');
    }

    public function handle(GlpiService $glpiService): void
    {
        $ingreso = Ingreso::query()->find($this->ingresoId);
        if (! $ingreso instanceof Ingreso) {
            return;
        }

        if ($ingreso->estado === IngresoStatus::TicketCreado && filled($ingreso->glpi_ticket_id)) {
            return;
        }

        $subsystem = Subsystem::query()->where('slug', 'glpi')->activos()->first();
        if (! $subsystem instanceof Subsystem) {
            $this->registrarFallo($ingreso, 'Subsistema GLPI não encontrado ou inativo.');

            return;
        }

        $resultado = $glpiService->crearTicket($subsystem, $this->datosTicket($ingreso));

        if (! $resultado->success) {
            throw new \RuntimeException($resultado->mensaje ?? 'Falha ao criar ticket no GLPI.');
        }

        $ingreso->forceFill([
            'glpi_ticket_id' => $resultado->externalAccountId,
            'estado' => IngresoStatus::TicketCreado,
            'error' => null,
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        $ingreso = Ingreso::query()->find($this->ingresoId);
        if (! $ingreso instanceof Ingreso) {
            return;
        }

        $this->registrarFallo($ingreso, $exception?->getMessage() ?: 'Falha desconhecida ao criar ticket no GLPI.');
    }

    private function registrarFallo(Ingreso $ingreso, string $mensaje): void
    {
        $ingreso->forceFill([
            'estado' => IngresoStatus::TicketFallido,
            'error' => $mensaje,
        ])->save();
    }

    /**
     * @return array{titulo: string, contenido: string}
     */
    private function datosTicket(Ingreso $ingreso): array
    {
        $documentos = collect($ingreso->documentos ?? [])
            ->filter(fn ($d) => is_array($d))
            ->map(function (array $d): string {
                $codigo = $d['tipo_codigo'] ?? null;
                $nome = (string) ($d['tipo_nome'] ?? $d['tipo'] ?? '-');
                $tipo = e(is_string($codigo) && $codigo !== '' ? $codigo.' - '.$nome : $nome);
                if (($d['status_classificacao'] ?? null) === 'pendente_de_classificacao') {
                    $tipo .= ' - Pendente de classificação';
                }
                $nombre = e((string) ($d['nombre'] ?? '-'));

                return "<li>{$tipo}: {$nombre}</li>";
            })
            ->implode('');

        $candidaturaId = $ingreso->candidatura_id;
        $gestorUser = $ingreso->gestorUser instanceof GestorUser ? $ingreso->gestorUser : null;

        $nombreCompleto = $gestorUser?->nombre_completo ?? '-';
        $cpf = $gestorUser?->cpf ?? '-';
        $empresa = $gestorUser?->empresa ?? '-';
        $emailPersonal = $gestorUser?->email_personal ?? '-';
        $emailCorporativo = $gestorUser?->email_corporativo ?? '-';
        $telefonoPersonal = $gestorUser?->telefono_personal ?? '-';

        $contenido = '<h2>Dados de Identificação</h2>'
            .'<p>'
            .'1) Candidatura: '.e((string) $candidaturaId).'<br>'
            .'2) Empresa: '.e((string) $empresa).'<br>'
            .'3) CPF: '.e((string) $cpf).'<br>'
            .'4) Nome e sobrenome: '.e((string) $nombreCompleto).'<br>'
            .'5) E-mail corporativo: '.e((string) $emailCorporativo)
            .'</p>'
            .'<h2>Dados de contato</h2>'
            .'<p>'
            .'1) E-mail pessoal: '.e((string) $emailPersonal).'<br>'
            .'2) Telefone pessoal: '.e((string) $telefonoPersonal)
            .'</p>'
            .'<h2>Documentos recebidos</h2>'
            .($documentos !== '' ? "<ul>{$documentos}</ul>" : '<p>Nenhum documento informado</p>');

        return [
            'titulo' => 'Ingresso ATS - '.$candidaturaId,
            'contenido' => $contenido,
            'categoria_id' => 82, // TI
        ];
    }
}
