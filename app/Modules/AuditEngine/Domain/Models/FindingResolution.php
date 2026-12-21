<?php

namespace App\Modules\AuditEngine\Domain\Models;

use App\Models\User;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FindingResolution extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'finding_id',
        'resolution_type',
        'justification',
        'evidence_object_id',
        'input_fingerprint',
        'status',
        'proposed_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(EvidenceObject::class, 'evidence_object_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(FindingReviewDecision::class);
    }
}
