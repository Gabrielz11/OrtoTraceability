<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\SerializesExplicitFields;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Lote de importação nas respostas JSON: de quem enviou e confirmou, só id e nome. */
class ImportBatchResource extends JsonResource
{
    use SerializesExplicitFields;

    private const BATCH = [
        'id', 'tenant_id', 'import_type', 'source_system', 'original_filename', 'file_sha256', 'status',
        'total_rows', 'valid_rows', 'rejected_rows', 'committed_rows', 'uploaded_by', 'committed_by',
        'committed_at', 'created_at', 'updated_at',
    ];

    private const RECORD = [
        'id', 'tenant_id', 'import_batch_id', 'row_number', 'raw_payload', 'normalized_payload', 'row_hash',
        'status', 'error_messages', 'target_entity_type', 'target_entity_id', 'created_at', 'updated_at',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->only($this->resource, self::BATCH, [
            'records'   => fn (Collection $records) => $records->map(fn (Model $record) => $this->only($record, self::RECORD))->all(),
            'uploader'  => $this->actor(...),
            'committer' => $this->actor(...),
        ]);
    }
}
