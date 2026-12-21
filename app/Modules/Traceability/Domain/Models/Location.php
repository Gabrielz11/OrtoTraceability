<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Location extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'organization_id', 'code', 'name', 'kind', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
