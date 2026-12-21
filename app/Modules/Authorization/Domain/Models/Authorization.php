<?php

namespace App\Modules\Authorization\Domain\Models;

use App\Models\User;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Authorization extends Model
{
    use BelongsToTenant;
    protected $table = 'authorizations';

    protected $fillable = [
        'tenant_id', 'surgery_id', 'revision', 'supersedes_id',
        'plano_saude', 'codigo_autorizacao',
        'data_autorizacao', 'validade_autorizacao',
        'effective_at', 'confirmed_at', 'confirmed_by',
        'status', 'document_state', 'completeness_status',
        'observacoes', 'revision_reason', 'registrado_por', 'source_system',
    ];

    protected $casts = [
        'revision'             => 'integer',
        'data_autorizacao'     => 'date',
        'validade_autorizacao' => 'date',
        'effective_at'         => 'datetime',
        'confirmed_at'         => 'datetime',
    ];

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function isEditable(): bool
    {
        return ($this->document_state ?? 'draft') === 'draft';
    }

    public function isConfirmed(): bool
    {
        return in_array($this->document_state, ['confirmed', 'superseded'], true) && $this->confirmed_at !== null;
    }

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AuthorizationItem::class);
    }

    public function isVencida(): bool
    {
        return $this->validade_autorizacao && $this->validade_autorizacao->isPast();
    }

    public function isRecebida(): bool
    {
        return in_array($this->status, ['recebida', 'parcial']);
    }
}
