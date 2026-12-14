<?php

namespace App\Services;

use App\Contracts\DestinoDocumentosInterface;
use App\Enums\TipoDocumentoIngreso;
use App\Exceptions\ProvisioningException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class IngresoCandidaturaService
{
    public function __construct(
        private readonly DestinoDocumentosInterface $destinoDocumentos,
    ) {}

    /**
     * Valida el zip, invoca el destino de documentos y devuelve el manifiesto.
     *
     * @param  array<int, array{tipo: string, tipo_id?: int|string|null, tipo_codigo?: ?string, tipo_nome?: ?string, archivo: string, sha256: string}>  $documentosEsperados
     * @return array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string}>
     */
    public function procesar(UploadedFile $archivo, array $documentosEsperados, array $contexto = []): array
    {
        $directorioTemporal = $this->crearDirectorioTemporal();

        try {
            $archivosZip = $this->extraerZip($archivo, $directorioTemporal);
            $manifiesto = $this->validarDocumentos($directorioTemporal, $documentosEsperados, $archivosZip);
            $this->avisarObrigatoriosAusentes($manifiesto);
            $manifiesto = $this->almacenarDocumentos($manifiesto, $contexto);
            $this->destinoDocumentos->enviar($this->documentosParaDestino($directorioTemporal, $manifiesto), $contexto);

            return array_map(static fn (array $documento): array => [
                'tipo' => $documento['tipo'],
                'tipo_id' => $documento['tipo_id'],
                'tipo_codigo' => $documento['tipo_codigo'],
                'tipo_nome' => $documento['tipo_nome'],
                'status_classificacao' => $documento['status_classificacao'],
                'nombre' => $documento['nombre'],
                'tamano' => $documento['tamano'],
                'sha256' => $documento['sha256'],
                'archivo_path' => $documento['archivo_path'] ?? null,
                'data_vencimiento' => $documento['data_vencimiento'] ?? null,
            ], $manifiesto);
        } finally {
            File::deleteDirectory($directorioTemporal);
            @rmdir(dirname($directorioTemporal));
        }
    }

    private function crearDirectorioTemporal(): string
    {
        $directorio = storage_path('app/tmp/ingresos/'.(string) Str::uuid());
        File::ensureDirectoryExists($directorio);

        return $directorio;
    }

    /**
     * @return array<string, true>
     */
    private function extraerZip(UploadedFile $archivo, string $directorioTemporal): array
    {
        $zip = new ZipArchive;
        $abierto = $zip->open($archivo->getRealPath());

        if ($abierto !== true) {
            throw new ProvisioningException('Não foi possível abrir o arquivo zip.');
        }

        try {
            $maxArchivos = (int) config('ingresos.max_archivos', 50);
            $maxBytes = (int) config('ingresos.max_bytes_descomprimidos', 300 * 1024 * 1024);
            $totalBytes = 0;
            $archivos = 0;
            $rutasVistas = [];
            $archivosDocumentos = [];
            $extensionesConfiguradas = array_map('strtolower', (array) config('ingresos.extensiones_permitidas', ['pdf', 'jpg', 'jpeg', 'png']));
            $extensionesPermitidas = array_intersect(['pdf', 'jpg', 'jpeg', 'png'], $extensionesConfiguradas);

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new ProvisioningException('O zip contém uma entrada inválida.');
                }

                $nombre = $stat['name'];
                $normalizado = $this->validarRutaZip($nombre);
                $esDirectorio = str_ends_with(str_replace('\\', '/', $nombre), '/');

                if ($esDirectorio) {
                    if ($normalizado !== 'documentos' && ! str_starts_with($normalizado, 'documentos/')) {
                        throw new ProvisioningException('O zip contém um diretório fora da pasta de documentos.');
                    }

                    continue;
                }

                if (isset($rutasVistas[$normalizado])) {
                    throw new ProvisioningException('O zip contém caminhos de arquivo duplicados.');
                }
                $rutasVistas[$normalizado] = true;

                if ($normalizado !== 'candidatura.json' && ! str_starts_with($normalizado, 'documentos/')) {
                    throw new ProvisioningException('O zip contém um arquivo fora de candidatura.json e da pasta documentos/.');
                }

                if (str_starts_with($normalizado, 'documentos/')) {
                    $extension = strtolower(pathinfo($normalizado, PATHINFO_EXTENSION));
                    if (! in_array($extension, $extensionesPermitidas, true)) {
                        throw new ProvisioningException('O zip contém um documento com extensão não permitida.');
                    }
                    $archivosDocumentos[$normalizado] = true;
                }

                $archivos++;
                if ($archivos > $maxArchivos) {
                    throw new ProvisioningException('O zip excede a quantidade máxima de arquivos permitida.');
                }

                $tamano = (int) $stat['size'];
                if ($tamano < 0) {
                    throw new ProvisioningException('O zip contém um arquivo com tamanho inválido.');
                }

                $totalBytes += $tamano;
                if ($totalBytes > $maxBytes) {
                    throw new ProvisioningException('O zip excede o tamanho máximo descomprimido permitido.');
                }

                $destino = $this->rutaSegura($directorioTemporal, $nombre);
                File::ensureDirectoryExists(dirname($destino));

                $contenido = $zip->getFromIndex($i);
                if ($contenido === false) {
                    throw new ProvisioningException('Não foi possível extrair um arquivo do zip.');
                }

                if (strlen($contenido) !== $tamano) {
                    $totalBytes = $totalBytes - $tamano + strlen($contenido);
                    if ($totalBytes > $maxBytes) {
                        throw new ProvisioningException('O zip excede o tamanho máximo descomprimido permitido.');
                    }
                }

                if (file_put_contents($destino, $contenido) === false) {
                    throw new ProvisioningException('Não foi possível extrair um arquivo do zip.');
                }
            }

            if (! isset($rutasVistas['candidatura.json'])) {
                throw new ProvisioningException('O zip não contém o arquivo candidatura.json na raiz.');
            }

            return $archivosDocumentos;
        } finally {
            $zip->close();
        }
    }

    private function validarRutaZip(string $nombre): string
    {
        if ($nombre === '' || str_contains($nombre, "\0")) {
            throw new ProvisioningException('O zip contém um caminho inválido.');
        }

        if (str_starts_with($nombre, '/') || str_starts_with($nombre, '\\') || preg_match('/^[A-Za-z]:/', $nombre) === 1) {
            throw new ProvisioningException('O zip contém um caminho absoluto não permitido.');
        }

        $normalizado = str_replace('\\', '/', $nombre);
        foreach (explode('/', rtrim($normalizado, '/')) as $segmento) {
            if ($segmento === '' || $segmento === '.' || $segmento === '..') {
                throw new ProvisioningException('O zip contém um caminho não permitido.');
            }
        }

        return rtrim($normalizado, '/');
    }

    private function rutaSegura(string $directorioTemporal, string $nombre): string
    {
        $normalizado = str_replace('\\', '/', $nombre);
        $ruta = $directorioTemporal.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $normalizado);
        $realBase = realpath($directorioTemporal);
        $dirDestino = dirname($ruta);
        File::ensureDirectoryExists($dirDestino);
        $realDestino = realpath($dirDestino);

        if ($realBase === false || $realDestino === false
            || ($realDestino !== $realBase && ! str_starts_with($realDestino, $realBase.DIRECTORY_SEPARATOR))) {
            throw new ProvisioningException('O zip contém um caminho fora do diretório temporário.');
        }

        return $realDestino.DIRECTORY_SEPARATOR.basename($ruta);
    }

    /**
     * @param  array<int, array{tipo: string, tipo_id?: int|string|null, tipo_codigo?: ?string, tipo_nome?: ?string, archivo: string, sha256: string}>  $documentosEsperados
     * @param  array<string, true>  $archivosZip
     * @return array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string, ruta_temporal: string}>
     */
    private function validarDocumentos(string $directorioTemporal, array $documentosEsperados, array $archivosZip): array
    {
        $manifiesto = [];
        $rutasManifiesto = [];

        foreach ($documentosEsperados as $indice => $documento) {
            $rutaRelativa = $this->validarRutaZip((string) $documento['archivo']);
            if (! str_starts_with($rutaRelativa, 'documentos/')) {
                throw new ProvisioningException('Cada documento deve estar dentro da pasta documentos/.');
            }

            if (isset($rutasManifiesto[$rutaRelativa])) {
                throw new ProvisioningException('O manifesto contém caminhos de documento duplicados.');
            }
            $rutasManifiesto[$rutaRelativa] = true;

            if (! isset($archivosZip[$rutaRelativa])) {
                throw new ProvisioningException('Um documento declarado no manifesto não está presente no zip.');
            }

            $rutaAbsoluta = $this->rutaSegura($directorioTemporal, $rutaRelativa);
            if (! is_file($rutaAbsoluta)) {
                throw new ProvisioningException('Um arquivo do zip não foi localizado após a extração.');
            }

            $extension = strtolower(pathinfo($rutaAbsoluta, PATHINFO_EXTENSION));
            if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                throw new ProvisioningException('O documento tem uma extensão não permitida.');
            }

            $sha256 = hash_file('sha256', $rutaAbsoluta);
            $esperado = $documento['sha256'] ?? '';
            if (! is_string($sha256) || preg_match('/\A[a-fA-F0-9]{64}\z/', (string) $esperado) !== 1
                || ! hash_equals(strtolower((string) $esperado), $sha256)) {
                throw new ProvisioningException('O hash SHA-256 do documento não confere com o manifesto.');
            }

            $tipoOriginal = (string) $documento['tipo'];
            [$tipoResolvido, $tipoId, $tipoNome, $statusClassificacao] = $this->resolverTipo($documento, (int) $indice);
            $manifiesto[] = [
                'tipo' => $tipoOriginal,
                'tipo_id' => $tipoId,
                'tipo_codigo' => $tipoResolvido->value,
                'tipo_nome' => $tipoNome,
                'status_classificacao' => $statusClassificacao,
                'nombre' => basename($rutaRelativa),
                'tamano' => (int) filesize($rutaAbsoluta),
                'sha256' => $sha256,
                'ruta_temporal' => $rutaAbsoluta,
                'data_vencimiento' => $documento['data_vencimiento'] ?? null,
            ];
        }

        if (array_diff_key($archivosZip, $rutasManifiesto) !== []) {
            throw new ProvisioningException('O manifesto deve corresponder exatamente aos arquivos da pasta documentos/.');
        }

        return $manifiesto;
    }

    /**
     * @param  array{tipo: string, tipo_id?: int|string|null, tipo_codigo?: ?string, tipo_nome?: ?string}  $documento
     * @return array{TipoDocumentoIngreso, ?int, string, string}
     */
    private function resolverTipo(array $documento, int $indice): array
    {
        $codigoInformado = $documento['tipo_codigo'] ?? null;
        $tipoCodigo = is_string($codigoInformado) && $codigoInformado !== ''
            ? TipoDocumentoIngreso::tryFrom($codigoInformado)
            : null;
        $tipoIdInformado = $documento['tipo_id'] ?? null;
        $tipoPorId = is_numeric($tipoIdInformado)
            ? TipoDocumentoIngreso::fromTipoId((int) $tipoIdInformado)
            : null;

        if ($tipoPorId !== null) {
            if ($tipoCodigo !== null && $tipoCodigo !== $tipoPorId) {
                Log::warning('O ID e o código do tipo de documento divergem; o ID informado será priorizado.', [
                    'indice_documento' => $indice,
                    'tipo_id' => (int) $tipoIdInformado,
                    'tipo_codigo' => $codigoInformado,
                ]);
            }

            $tipo = $tipoPorId;
        } else {
            $tipoPorCodigoComId = $tipoCodigo?->tipoId() !== null ? $tipoCodigo : null;
            $tipoPorSlug = TipoDocumentoIngreso::fromSlug((string) $documento['tipo']);

            if ($tipoPorCodigoComId !== null) {
                $tipo = $tipoPorCodigoComId;
            } elseif ($tipoPorSlug?->tipoId() !== null) {
                $tipo = $tipoPorSlug;
            } else {
                $tipo = $tipoCodigo ?? $tipoPorSlug ?? TipoDocumentoIngreso::Outro;
            }
        }

        $tipoId = $tipo->tipoId();
        $nomeInformado = $documento['tipo_nome'] ?? null;
        $nome = is_string($nomeInformado) && trim($nomeInformado) !== ''
            ? $nomeInformado
            : ($tipo === TipoDocumentoIngreso::Outro ? (string) $documento['tipo'] : $tipo->etiqueta());
        $statusClassificacao = $tipoId === null ? 'pendente_de_classificacao' : 'classificado';

        if ($tipoId === null) {
            $motivo = match (true) {
                $tipo !== TipoDocumentoIngreso::Outro => 'tipo_sem_id_cadastrado',
                is_string($codigoInformado) && $codigoInformado !== '' && $tipoCodigo === null => 'tipo_codigo_desconhecido',
                default => 'tipo_slug_desconhecido',
            };
            Log::warning('Documento de ingresso pendente de classificação.', [
                'indice_documento' => $indice,
                'motivo' => $motivo,
            ]);
        }

        return [$tipo, $tipoId, $nome, $statusClassificacao];
    }

    /**
     * @param  array<int, array{tipo_codigo: string}>  $manifiesto
     */
    private function avisarObrigatoriosAusentes(array $manifiesto): void
    {
        $presentes = array_unique(array_column($manifiesto, 'tipo_codigo'));
        $ausentes = array_values(array_map(
            static fn (TipoDocumentoIngreso $tipo): string => $tipo->value,
            array_filter(
                TipoDocumentoIngreso::cases(),
                static fn (TipoDocumentoIngreso $tipo): bool => $tipo->obrigatorio() && ! in_array($tipo->value, $presentes, true),
            ),
        ));

        if ($ausentes !== []) {
            Log::warning('O ingresso recebeu documentos, mas faltam tipos obrigatórios.', [
                'tipos_ausentes' => $ausentes,
            ]);
        }
    }

    /**
     * @param  array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string, ruta_temporal: string}>  $manifiesto
     * @return array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string, ruta_temporal: string, archivo_path: string}>
     */
    private function almacenarDocumentos(array $manifiesto, array $contexto): array
    {
        $prefijo = 'ingresos/'.($contexto['candidatura_id'] ?? (string) Str::uuid());

        foreach ($manifiesto as $i => $documento) {
            $nombre = basename((string) $documento['nombre']);
            $ruta = $prefijo.'/'.Str::uuid().'_'.$nombre;
            Storage::put($ruta, File::get($documento['ruta_temporal']));
            $manifiesto[$i]['archivo_path'] = $ruta;
        }

        return $manifiesto;
    }

    /**
     * @param  array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string, ruta_temporal: string}>  $manifiesto
     * @return array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string, ruta_temporal: string}>
     */
    private function documentosParaDestino(string $directorioTemporal, array $manifiesto): array
    {
        // Ya validados y con rutas dentro del temporal.
        return $manifiesto;
    }
}
