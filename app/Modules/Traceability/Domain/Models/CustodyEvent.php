<?php

namespace App\Modules\Traceability\Domain\Models;

use App\Models\User;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * Append-only custody event ledger (BR-015, AT-17).
 * Confirmed events cannot be updated or deleted; corrections use reversal events.
 */
class CustodyEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'event_uuid', 'event_type', 'surgery_id',
        'from_location_id', 'to_location_id', 'occurred_at', 'recorded_at',
        'actor_user_id', 'source_system', 'reason', 'correlation_id',
        'reversal_of_event_id', 'metadata',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'recorded_at' => 'datetime',
        'metadata'    => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new RuntimeException('Eventos de custódia confirmados são append-only e não podem ser editados. Use evento de compensação (reversal).');
        });

        static::deleting(function () {
            throw new RuntimeException('Eventos de custódia confirmados são append-only e não podem ser excluídos.');
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MovementLine::class);
    }

    public function surgery(): BelongsTo
    {
        return $this->belongsTo(Surgery::class);
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_event_id');
    }
}
