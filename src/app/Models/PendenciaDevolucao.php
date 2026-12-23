<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendenciaDevolucao extends Model
{
    use HasFactory;

    protected $table = 'pendencias_devolucao';

    protected $fillable = [
        'gestor_user_id',
        'clave',
        'item_type',
        'item_id',
        'nombre',
        'serial',
        'accion',
        'motivo',
        'fuentes',
        'documentos_firma',
        'documentos_cartorial',
        'termo_entrega_id',
        'termo_devolucao_id',
        'origen',
        'estado',
        'solicitada_por',
        'solicitada_at',
        'cerrada_por',
        'cerrada_at',
        'cierre_motivo',
    ];

    protected $casts = [
        'fuentes' => 'array',
        'documentos_cartorial' => 'array',
        'solicitada_at' => 'datetime',
        'cerrada_at' => 'datetime',
    ];

    /** @return BelongsTo<GestorUser, $this> */
    public function gestorUser(): BelongsTo
    {
        return $this->belongsTo(GestorUser::class, 'gestor_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function solicitadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitada_por');
    }

    /** @return BelongsTo<User, $this> */
    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }

    /** @return BelongsTo<Termo, $this> */
    public function termoEntrega(): BelongsTo
    {
        return $this->belongsTo(Termo::class, 'termo_entrega_id');
    }

    /** @return BelongsTo<Termo, $this> */
    public function termoDevolucao(): BelongsTo
    {
        return $this->belongsTo(Termo::class, 'termo_devolucao_id');
    }
}
