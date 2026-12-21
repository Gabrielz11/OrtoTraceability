<?php

namespace App\Modules\AuditEngine\Domain\Models;

use App\Modules\Surgery\Domain\Models\Surgery;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AuditRun extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'surgery_id', 'trigger', 'reference_time', 'rule_set_version',
        'input_snapshot', 'input_snapshot_hash', 'status', 'overall_outcome',
        'error_message', 'triggered_by', 'started_at', 'completed_at',
    ];

    protected $casts = [
        'reference_time' => 'datetime',
        'input_snapshot' => 'array',
        'started_at'     => 'datetime',
        'completed_at'   => 'datetime',
    ];

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(FindingOccurrence::class);
    }
}
