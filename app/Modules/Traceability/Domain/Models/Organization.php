<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'code', 'name', 'kind', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }
}
