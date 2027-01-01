<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class DeviceLot extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'product_template_id', 'lot_code', 'expiry_date', 'status'];

    protected $casts = ['expiry_date' => 'date'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductTemplate::class, 'product_template_id');
    }

    public function serializedUnits(): HasMany
    {
        return $this->hasMany(SerializedUnit::class);
    }

    public function isExpiredAt(?Carbon $referenceDate = null): bool
    {
        if (!$this->expiry_date) {
            return false;
        }

        $ref = ($referenceDate?->copy() ?? now())->startOfDay();
        return $this->expiry_date->copy()->startOfDay()->lt($ref);
    }

    public function isNearExpiry(int $days = 30): bool
    {
        return $this->expiry_date !== null && !$this->isExpiredAt() && $this->expiry_date->lte(today()->addDays($days));
    }

    public function isBlockedForDispatch(?Carbon $referenceDate = null): bool
    {
        return in_array($this->status, ['blocked', 'quarantined', 'expired'], true)
            || $this->isExpiredAt($referenceDate);
    }
}
