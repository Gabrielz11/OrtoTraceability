<?php

namespace App\Modules\Billing\Domain\Models;

use App\Modules\Surgery\Domain\Models\Surgery;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingObservation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'surgery_id', 'source_system', 'external_document_ref',
        'revision', 'supersedes_id', 'document_state', 'completeness_status',
        'observed_at', 'confirmed_at', 'recorded_by', 'revision_reason', 'metadata',
    ];

    protected $casts = [
        'revision'     => 'integer',
        'observed_at'  => 'datetime',
        'confirmed_at' => 'datetime',
        'metadata'     => 'array',
    ];

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BillingObservationLine::class);
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }
}
