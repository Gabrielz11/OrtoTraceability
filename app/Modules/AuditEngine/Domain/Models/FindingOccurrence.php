<?php

namespace App\Modules\AuditEngine\Domain\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FindingOccurrence extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'audit_run_id', 'finding_id', 'rule_key', 'rule_version',
        'subject_key', 'outcome', 'severity', 'expected_value', 'observed_value',
        'delta_value', 'unit', 'potential_amount', 'currency', 'evidence_refs',
        'missing_inputs', 'explanation', 'input_fingerprint',
    ];

    protected $casts = [
        'potential_amount' => 'decimal:4',
        'evidence_refs'    => 'array',
        'missing_inputs'   => 'array',
    ];

    public function auditRun(): BelongsTo
    {
        return $this->belongsTo(AuditRun::class);
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }
}
