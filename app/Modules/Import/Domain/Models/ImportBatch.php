<?php

namespace App\Modules\Import\Domain\Models;

use App\Models\User;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportBatch extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'import_type',
        'source_system',
        'original_filename',
        'file_sha256',
        'status',
        'total_rows',
        'valid_rows',
        'rejected_rows',
        'committed_rows',
        'uploaded_by',
        'committed_by',
        'committed_at',
    ];

    protected $casts = [
        'total_rows'     => 'integer',
        'valid_rows'     => 'integer',
        'rejected_rows'  => 'integer',
        'committed_rows' => 'integer',
        'committed_at'   => 'datetime',
    ];

    public function records(): HasMany
    {
        return $this->hasMany(SourceRecord::class)->orderBy('row_number');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function committer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committed_by');
    }
}
