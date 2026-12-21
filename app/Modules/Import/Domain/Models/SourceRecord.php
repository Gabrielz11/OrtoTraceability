<?php

namespace App\Modules\Import\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceRecord extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'import_batch_id',
        'row_number',
        'raw_payload',
        'normalized_payload',
        'row_hash',
        'status',
        'error_messages',
        'target_entity_type',
        'target_entity_id',
    ];

    protected $casts = [
        'row_number'         => 'integer',
        'raw_payload'        => 'array',
        'normalized_payload' => 'array',
        'error_messages'     => 'array',
        'target_entity_id'   => 'integer',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
