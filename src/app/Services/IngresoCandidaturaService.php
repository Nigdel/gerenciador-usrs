<?php

namespace App\Services;

use App\Contracts\DestinoDocumentosInterface;
use App\Exceptions\ProvisioningException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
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
     * @param  array<int, array{tipo: string, archivo: string, sha256?: ?string}>  $documentosEsperados
     * @return array<int, array{tipo: string, nombre: string, tamano: int, sha256: ?string}>
     */
    public function procesar(UploadedFile $archivo, array $documentosEsperados, array $contexto = []): array
    {
        $directorioTemporal = $this->crearDirectorioTemporal();

        try {
            $this->extraerZip($archivo, $directorioTemporal);
            $manifiesto = $this->validarDocumentos($directorioTemporal, $documentosEsperados);
            $manifiesto = $this->almacenarDocumentos($manifiesto, $contexto);
            $this->destinoDocumentos->enviar($this->documentosParaDestino($directorioTemporal, $manifiesto), $contexto);

            return array_map(static fn (array $documento): array => [
                'tipo' => $documento['tipo'],
                'nombre' => $documento['nombre'],
                'tamano' => $documento['tamano'],
                'sha256' => $documento['sha256'],
                'archivo_path' => $documento['archivo_path'] ?? null,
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

    private function extraerZip(UploadedFile $archivo, string $directorioTemporal): void
    {
        $zip = new ZipArchive;
        $abierto = $zip->open($archivo->getRealPath());

        if ($abierto !== true) {
            throw new ProvisioningException('Não foi possível abrir o arquivo zip.');
        }

        try {
            $maxArchivos = (int) config('ingresos.max_archivos', 50);
            $maxBytes = (int) config('ingresos.max_bytes_descomprimidos', 100 * 1024 * 1024);
            $totalBytes = 0;
            $archivos = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new ProvisioningException('O zip contém uma entrada inválida.');
                }

                $nombre = $stat['name'];
                $this->validarRutaZip($nombre);

                if (str_ends_with($nombre, '/')) {
                    continue;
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
                    // Defensa adicional ante entradas inconsistentes.
                    $totalBytes = $totalBytes - $tamano + strlen($contenido);
                    if ($totalBytes > $maxBytes) {
                        throw new ProvisioningException('O zip excede o tamanho máximo descomprimido permitido.');
                    }
                }

                file_put_contents($destino, $contenido);
            }
        } finally {
            $zip->close();
        }
    }

    private function validarRutaZip(string $nombre): void
    {
        if ($nombre === '' || str_contains($nombre, "\0")) {
            throw new ProvisioningException('O zip contém um caminho inválido.');
        }

        if (str_starts_with($nombre, '/') || str_starts_with($nombre, '\\') || preg_match('/^[A-Za-z]:/', $nombre) === 1) {
            throw new ProvisioningException('O zip contém um caminho absoluto não permitido.');
        }

        $normalizado = str_replace('\\', '/', $nombre);
        foreach (explode('/', $normalizado) as $segmento) {
            if ($segmento === '..') {
                throw new ProvisioningException('O zip contém um caminho não permitido.');
            }
        }
    }

    private function rutaSegura(string $directorioTemporal, string $nombre): string
    {
        $normalizado = str_replace('\\', '/', $nombre);
        $ruta = $directorioTemporal.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $normalizado);
        $realBase = realpath($directorioTemporal);
        $dirDestino = dirname($ruta);
        File::ensureDirectoryExists($dirDestino);
        $realDestino = realpath($dirDestino);

        if ($realBase === false || $realDestino === false || ! str_starts_with($realDestino, $realBase)) {
            throw new ProvisioningException('O zip contém um caminho fora do diretório temporário.');
        }

        return $realDestino.DIRECTORY_SEPARATOR.basename($ruta);
    }

    /**
     * @param  array<int, array{tipo: string, archivo: string, sha256?: ?string}>  $documentosEsperados
     * @return array<int, array{tipo: string, nombre: string, tamano: int, sha256: ?string, ruta_temporal: string}>
     */
    private function validarDocumentos(string $directorioTemporal, array $documentosEsperados): array
    {
        $extensiones = array_map('strtolower', (array) config('ingresos.extensiones_permitidas', ['pdf', 'jpg', 'jpeg', 'png']));
        $manifiesto = [];

        foreach ($documentosEsperados as $documento) {
            $rutaRelativa = (string) $documento['archivo'];
            $this->validarRutaZip($rutaRelativa);

            $rutaAbsoluta = $this->rutaSegura($directorioTemporal, $rutaRelativa);
            if (! is_file($rutaAbsoluta)) {
                throw new ProvisioningException('Falta um documento declarado no manifesto: '.$rutaRelativa);
            }

            $extension = strtolower(pathinfo($rutaAbsoluta, PATHINFO_EXTENSION));
            if (! in_array($extension, $extensiones, true)) {
                throw new ProvisioningException('O documento tem uma extensão não permitida: '.$rutaRelativa);
            }

            $sha256 = hash_file('sha256', $rutaAbsoluta);
            $esperado = $documento['sha256'] ?? null;
            if (is_string($esperado) && $esperado !== '' && ! hash_equals(strtolower($esperado), $sha256)) {
                throw new ProvisioningException('O hash SHA-256 não confere para o documento: '.$rutaRelativa);
            }

            $manifiesto[] = [
                'tipo' => (string) $documento['tipo'],
                'nombre' => basename($rutaRelativa),
                'tamano' => (int) filesize($rutaAbsoluta),
                'sha256' => $sha256,
                'ruta_temporal' => $rutaAbsoluta,
            ];
        }

        return $manifiesto;
    }

    /**
     * @param  array<int, array{tipo: string, nombre: string, tamano: int, sha256: ?string, ruta_temporal: string}>  $manifiesto
     * @return array<int, array{tipo: string, nombre: string, tamano: int, sha256: ?string, ruta_temporal: string, archivo_path: string}>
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
     * @param  array<int, array{tipo: string, nombre: string, tamano: int, sha256: ?string, ruta_temporal: string}>  $manifiesto
     * @return array<int, array{tipo: string, nombre: string, tamano: int, sha256: ?string, ruta_temporal: string}>
     */
    private function documentosParaDestino(string $directorioTemporal, array $manifiesto): array
    {
        // Ya validados y con rutas dentro del temporal.
        return $manifiesto;
    }
}
