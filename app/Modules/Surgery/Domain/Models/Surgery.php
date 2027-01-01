<?php

namespace App\Modules\Surgery\Domain\Models;

use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Kit\Domain\Models\SurgeryKit;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Traits\BelongsToTenant;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Surgery extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $table = 'surgeries';

    protected $fillable = [
        'data_hora',
        'procedimento',
        'hospital',
        'hospital_organization_id',
        'plano_saude',
        'medico',
        'paciente',
        'status',
        'observacoes',
    ];

    protected $casts = [
        'data_hora' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Excluir esconderia das consultas um caso que ainda responde por material.
        static::deleting(function (Surgery $surgery) {
            if (CustodyEvent::withoutGlobalScope('tenant')->where('surgery_id', $surgery->id)->exists()) {
                throw new DomainException('Esta cirurgia tem movimentações de custódia e não pode ser excluída. Cancele-a, se for o caso.');
            }
        });
    }

    protected static function newFactory()
    {
        return \Database\Factories\SurgeryFactory::new();
    }

    // ── Relationships ──────────────────────────────────────────

    public function materials()
    {
        return $this->belongsToMany(Material::class, 'surgery_material', 'surgery_id', 'material_item_id')
            ->withPivot(['acao', 'stock_item_id', 'dentro_autorizacao', 'justificativa_uso'])
            ->withTimestamps();
    }

    public function kits(): HasMany
    {
        return $this->hasMany(SurgeryKit::class);
    }

    public function authorizations(): HasMany
    {
        return $this->hasMany(Authorization::class)->orderBy('revision');
    }

    /** A guia vigente. O rascunho mais novo só aparece enquanto não houver nenhuma confirmada. */
    public function authorization(): HasOne
    {
        return $this->hasOne(Authorization::class)->ofMany(['revision' => 'max'], fn ($query) => $query
            ->where(fn ($eligible) => $eligible
                ->where('authorizations.document_state', 'confirmed')
                ->orWhere(fn ($draft) => $draft
                    ->where('authorizations.document_state', 'draft')
                    ->whereNotExists(fn ($confirmed) => $confirmed
                        ->from('authorizations as vigente')
                        ->whereColumn('vigente.surgery_id', 'authorizations.surgery_id')
                        ->where('vigente.document_state', 'confirmed')))));
    }
}
