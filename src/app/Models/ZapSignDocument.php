<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Un documento enviado a firmar a ZapSign.
 *
 * El token es el id del documento en ZapSign. `status` y `signers` son los
 * que devuelve la API en la última sincronización; `signed_path` apunta al
 * PDF firmado ya descargado en el disco privado, para no depender del
 * enlace temporal de ZapSign (caduca a la hora aprox.).
 */
class ZapSignDocument extends Model
{
    use HasFactory;

    protected $fillable = [
        'token',
        'nombre',
        'entorno',
        'status',
        'signers',
        'signed_path',
        'signed_at',
        'downloaded_at',
    ];

    protected $casts = [
        'signers' => 'array',
        'signed_at' => 'datetime',
        'downloaded_at' => 'datetime',
    ];

    /**
     * Los documentos cuyo PDF firmado todavía no se descargó: son los que
     * el comando de respaldo vuelve a consultar.
     */
    public function scopeSinDescargar(Builder $query): Builder
    {
        return $query->whereNull('downloaded_at');
    }
}
