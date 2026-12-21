<?php

namespace App\Modules\Evidence\Domain\Models;

use App\Models\User;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EvidenceObject extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'uuid', 'storage_disk', 'storage_key',
        'original_filename', 'mime_type', 'byte_size', 'sha256',
        'version', 'supersedes_id', 'status', 'source_system',
        'uploaded_by', 'metadata',
    ];

    protected $casts = [
        'byte_size' => 'integer',
        'version'   => 'integer',
        'metadata'  => 'array',
    ];

    public function links(): HasMany
    {
        return $this->hasMany(EvidenceLink::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }
}
