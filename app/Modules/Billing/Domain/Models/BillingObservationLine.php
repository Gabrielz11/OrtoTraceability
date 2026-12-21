<?php

namespace App\Modules\Billing\Domain\Models;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingObservationLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'billing_observation_id', 'product_template_id',
        'product_ref', 'business_line_key', 'line_type', 'reverses_line_id',
        'item_category', 'quantity', 'uom', 'unit_price', 'total_amount', 'currency',
    ];

    protected $casts = [
        'quantity'     => 'decimal:4',
        'unit_price'   => 'decimal:4',
        'total_amount' => 'decimal:4',
    ];

    public function observation(): BelongsTo
    {
        return $this->belongsTo(BillingObservation::class, 'billing_observation_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductTemplate::class, 'product_template_id');
    }
}
