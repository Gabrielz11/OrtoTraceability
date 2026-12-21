<?php

namespace App\Modules\Identity\Domain\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $table = 'tenants';

    protected $fillable = [
        'slug',
        'name',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public static function ensureDefault(): self
    {
        return static::firstOrCreate(
            ['slug' => 'tenant-demo-a'],
            ['name' => 'Tenant A — Demo', 'active' => true]
        );
    }
}
