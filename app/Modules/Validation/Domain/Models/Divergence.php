<?php

namespace App\Modules\Validation\Domain\Models;

use App\Modules\Material\Domain\Models\Material;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Models\User;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Divergence extends Model
{
    use BelongsToTenant;
    protected $fillable = [
        'material_id',
        'surgery_id',
        'rule_name',
        'severity',
        'message',
        'context',
        'status',
        'acknowledged_by',
        'acknowledged_at',
        'occurred_at',
    ];

    protected $casts = [
        'context'         => 'array',
        'acknowledged_at' => 'datetime',
        'occurred_at'     => 'datetime',
    ];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class, 'surgery_id');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    // Scopes
    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    public function scopeCritical($query)
    {
        return $query->where('severity', 'critical');
    }

    // Helpers
    public function isCritical(): bool
    {
        return $this->severity === 'critical';
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function severityColor(): string
    {
        return match ($this->severity) {
            'critical' => 'red',
            'high'     => 'orange',
            'warning'  => 'amber',
            default    => 'gray',
        };
    }
}
