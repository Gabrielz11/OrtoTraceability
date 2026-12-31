<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class MovementLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'custody_event_id', 'product_template_id',
        'device_lot_id', 'serialized_unit_id', 'quantity', 'uom', 'disposition', 'justification',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new RuntimeException('Linhas de movimentação confirmadas são append-only e não podem ser editadas.');
        });

        static::deleting(function () {
            throw new RuntimeException('Linhas de movimentação confirmadas são append-only e não podem ser excluídas.');
        });
    }

    public function custodyEvent(): BelongsTo
    {
        return $this->belongsTo(CustodyEvent::class);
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
        return $this->belongsTo(SerializedUnit::class);
    }
}
