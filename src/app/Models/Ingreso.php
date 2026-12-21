<?php

namespace App\Models;

use App\Enums\IngresoStatus;
use Database\Factories\IngresoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Ingreso extends Model
{
    /** @use HasFactory<IngresoFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'candidatura_id',
        'gestor_user_id',
        'provisioning_operation_id',
        'glpi_ticket_id',
        'estado',
        'error',
        'documentos',
        'subsistemas',
    ];

    protected $casts = [
        'estado' => IngresoStatus::class,
        'documentos' => 'array',
        'subsistemas' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $ingreso): void {
            $ingreso->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<GestorUser, $this> */
    public function gestorUser(): BelongsTo
    {
        return $this->belongsTo(GestorUser::class);
    }

    /** @return BelongsTo<ProvisioningOperation, $this> */
    public function provisioningOperation(): BelongsTo
    {
        return $this->belongsTo(ProvisioningOperation::class);
    }
}
