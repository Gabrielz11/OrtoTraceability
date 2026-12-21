<?php

namespace App\Modules\AuditEngine\Domain\Models;

use App\Models\User;
use App\Traits\BelongsToTenant;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FindingReviewDecision extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'finding_id',
        'finding_resolution_id',
        'decision',
        'notes',
        'reviewer_id',
        'decided_at',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new DomainException('FindingReviewDecision é append-only e não pode ser alterado.');
        });

        static::deleting(function () {
            throw new DomainException('FindingReviewDecision é append-only e não pode ser excluído.');
        });
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }

    public function resolution(): BelongsTo
    {
        return $this->belongsTo(FindingResolution::class, 'finding_resolution_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
