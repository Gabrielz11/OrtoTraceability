<?php

namespace App\Traits;

use App\Modules\Identity\Domain\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Enforces strict tenant isolation (BR-001):
 * - Automatically scopes all queries to the authenticated user's tenant_id.
 * - Always derives tenant_id from authenticated identity on creation (never trusts client input).
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (auth()->hasUser() && auth()->user()->tenant_id !== null) {
                $builder->where($builder->getModel()->getTable() . '.tenant_id', auth()->user()->tenant_id);
            }
        });

        static::creating(function ($model) {
            if (auth()->hasUser() && auth()->user()->tenant_id !== null) {
                // Always enforce authenticated tenant (BR-001)
                $model->tenant_id = auth()->user()->tenant_id;
            } elseif (empty($model->tenant_id)) {
                $model->tenant_id = Tenant::ensureDefault()->id;
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->withoutGlobalScope('tenant')
            ->where($this->getTable() . '.tenant_id', $tenantId);
    }
}
