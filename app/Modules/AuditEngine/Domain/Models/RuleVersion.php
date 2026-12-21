<?php

namespace App\Modules\AuditEngine\Domain\Models;

use Illuminate\Database\Eloquent\Model;

class RuleVersion extends Model
{
    protected $fillable = ['rule_key', 'version', 'status', 'effective_at', 'config_hash', 'spec'];

    protected $casts = [
        'effective_at' => 'datetime',
        'spec'         => 'array',
    ];
}
