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
