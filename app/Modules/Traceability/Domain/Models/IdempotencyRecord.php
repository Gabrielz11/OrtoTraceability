<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class IdempotencyRecord extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'operation', 'idempotency_key',
        'request_hash', 'status', 'result_ref', 'response_payload',
    ];

    protected $casts = [
        'response_payload' => 'array',
    ];
}
