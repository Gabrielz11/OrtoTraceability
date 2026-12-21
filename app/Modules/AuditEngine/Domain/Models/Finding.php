<?php

namespace App\Modules\AuditEngine\Domain\Models;

use App\Modules\Surgery\Domain\Models\Surgery;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Finding extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'surgery_id', 'rule_key', 'subject_key', 'stable_key',
        'current_status', 'last_outcome', 'severity', 'last_run_id',
        'last_input_fingerprint', 'reopened_count',
    ];

    protected $casts = [
        'reopened_count' => 'integer',
    ];

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(FindingOccurrence::class);
    }

    public function resolutions(): HasMany
    {
        return $this->hasMany(FindingResolution::class)->latest('id');
    }

    public function reviewDecisions(): HasMany
    {
        return $this->hasMany(FindingReviewDecision::class)->latest('id');
    }

    public function lastRun(): BelongsTo
    {
        return $this->belongsTo(AuditRun::class, 'last_run_id');
    }
}
