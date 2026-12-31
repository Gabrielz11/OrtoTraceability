<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerializedUnit extends Model
{
    use BelongsToTenant;

    /** Status da unidade conforme o estado de custódia em que ela está. */
    private const STATUS_BY_CUSTODY_STATE = [
        'available'         => 'available',
        'in_transit'        => 'in_transit',
        'case_custody'      => 'external_custody',
        'return_inspection' => 'external_custody',
        'consumed'          => 'consumed',
        'discarded'         => 'discarded',
        'quarantine'        => 'quarantined',
    ];

    public static function statusFor(string $custodyState): string
    {
        return self::STATUS_BY_CUSTODY_STATE[$custodyState];
    }

    protected $fillable = [
        'tenant_id', 'product_template_id', 'device_lot_id',
        'namespace', 'serial_number', 'status',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductTemplate::class, 'product_template_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(DeviceLot::class, 'device_lot_id');
    }
}
