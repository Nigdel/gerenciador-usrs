<?php

namespace App\Models;

use App\Enums\CartorialDocumentoEstado;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartorialDocumento extends Model
{
    use HasFactory;

    protected $table = 'cartorial_documentos';

    protected $fillable = [
        'user_subsystem_account_id',
        'tipo',
        'data_vencimiento',
        'archivo_path',
        'estado',
        'respuesta',
        'intentos',
    ];

    protected $casts = [
        'tipo' => 'integer',
        'data_vencimiento' => 'date',
        'estado' => CartorialDocumentoEstado::class,
        'respuesta' => 'array',
        'intentos' => 'integer',
    ];

    /** @return BelongsTo<UserSubsystemAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(UserSubsystemAccount::class, 'user_subsystem_account_id');
    }

    /**
     * El último error del envío, listo para mostrar en la interfaz (pt-BR).
     *
     * Los registros anteriores a la traducción de la interfaz guardaron el
     * mensaje del job en español en `respuesta.error`; esos textos se
     * traducen aquí, al presentarlos, sin reescribir el histórico. Los
     * mensajes nuevos ya nacen en portugués y pasan tal cual.
     */
    public function mensajeErrorVisible(): ?string
    {
        $error = $this->respuesta['error'] ?? null;

        if (! is_string($error) || $error === '') {
            return null;
        }

        $exactos = [
            'El documento cartorial no tiene una cuenta/subsistema asociado.' => 'O documento cartorial não tem uma conta/subsistema associado.',
            'Aún no existe id_cartorial_dado para la cuenta; se reintentará cuando esté disponible.' => 'Ainda não existe id_cartorial_dado para a conta; a tentativa será repetida quando estiver disponível.',
            'Falló el envío del documento al cartorial.' => 'Falhou o envio do documento ao cartorial.',
        ];

        if (isset($exactos[$error])) {
            return $exactos[$error];
        }

        $prefijos = [
            'No se encontró el archivo del documento cartorial: ' => 'Não foi encontrado o arquivo do documento cartorial: ',
            'Error de comunicación con Cartorial: ' => 'Erro de comunicação com o Cartorial: ',
        ];

        foreach ($prefijos as $origen => $destino) {
            if (str_starts_with($error, $origen)) {
                return $destino.substr($error, strlen($origen));
            }
        }

        return $error;
    }
}
