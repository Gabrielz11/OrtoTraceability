<?php

namespace App\Modules\Surgery\Domain\Models;

use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Kit\Domain\Models\SurgeryKit;
use App\Modules\Material\Domain\Models\Material;
use App\Traits\BelongsToTenant;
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
        'plano_saude',
        'medico',
        'paciente',
        'status',
        'observacoes',
    ];

    protected $casts = [
        'data_hora' => 'datetime',
    ];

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

    public function authorization(): HasOne
    {
        return $this->hasOne(Authorization::class)->latestOfMany('revision');
    }
}
