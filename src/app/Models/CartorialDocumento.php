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
}
