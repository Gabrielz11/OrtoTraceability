<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BalanceProjection extends Model
{
    use BelongsToTenant;

    /** Estados em que o saldo pertence a uma cirurgia (D4). */
    public const CASE_SCOPED_STATES = ['in_transit', 'case_custody', 'return_inspection', 'consumed', 'discarded'];

    protected $fillable = [
        'tenant_id', 'bucket_key', 'product_template_id', 'surgery_id',
        'device_lot_id', 'serialized_unit_id', 'location_id',
        'custody_state', 'quantity', 'version',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'version'  => 'integer',
    ];

    public static function makeBucketKey(
        int $tenantId,
        int $productId,
        ?int $lotId,
        ?int $serialId,
        int $locationId,
        string $custodyState,
        ?int $surgeryId = null
    ): string {
        $key = sprintf(
            't:%d|p:%d|l:%s|s:%s|loc:%d|st:%s',
            $tenantId,
            $productId,
            $lotId ?? 'null',
            $serialId ?? 'null',
            $locationId,
            $custodyState
        );

        // Só os estados de caso levam a cirurgia: as demais chaves são as mesmas de antes.
        return in_array($custodyState, self::CASE_SCOPED_STATES, true)
            ? $key . '|c:' . ($surgeryId ?? 'null')
            : $key;
    }

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Surgery\Domain\Models\Surgery::class)->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductTemplate::class, 'product_template_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(DeviceLot::class, 'device_lot_id');
    }

    public function serializedUnit(): BelongsTo
    {
        return $this->belongsTo(SerializedUnit::class, 'serialized_unit_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
