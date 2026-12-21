<?php

namespace App\Modules\Evidence\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class SecurityAuditEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'stream', 'sequence', 'action', 'actor_user_id',
        'subject_type', 'subject_id', 'correlation_id', 'recorded_at',
        'format_version', 'payload', 'previous_hash', 'event_hash',
    ];

    protected $casts = [
        'sequence'       => 'integer',
        'format_version' => 'integer',
        'recorded_at'    => 'datetime',
        'payload'        => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new RuntimeException('Eventos de auditoria de segurança são append-only e não podem ser editados.');
        });

        static::deleting(function () {
            throw new RuntimeException('Eventos de auditoria de segurança são append-only e não podem ser excluídos.');
        });
    }
}
