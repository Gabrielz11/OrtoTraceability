<?php

namespace App\Modules\Evidence\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EvidenceLink extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'evidence_object_id', 'entity_type',
        'entity_id', 'link_type', 'created_by',
    ];

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(EvidenceObject::class, 'evidence_object_id');
    }
}
