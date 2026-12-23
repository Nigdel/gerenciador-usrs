<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendenciaDevolucaoRevision extends Model
{
    use HasFactory;

    protected $table = 'pendencia_devolucao_revisions';

    protected $fillable = [
        'gestor_user_id',
        'clave',
        'firma_documentos',
        'accion',
        'revisado_por',
    ];

    /** @return BelongsTo<GestorUser, $this> */
    public function gestorUser(): BelongsTo
    {
        return $this->belongsTo(GestorUser::class, 'gestor_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function revisadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }
}
