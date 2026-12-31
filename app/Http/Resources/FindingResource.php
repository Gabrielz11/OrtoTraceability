<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\SerializesExplicitFields;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Achado de auditoria nas respostas JSON. Só sai o que está listado aqui.
 * Resolução e decisão de revisão têm a lista no mesmo lugar porque aparecem dentro do achado.
 */
class FindingResource extends JsonResource
{
    use SerializesExplicitFields;

    private const FINDING = [
        'id', 'tenant_id', 'surgery_id', 'rule_key', 'subject_key', 'stable_key', 'current_status', 'last_outcome',
        'severity', 'last_run_id', 'last_input_fingerprint', 'reopened_count', 'created_at', 'updated_at',
    ];

    private const AUDIT_RUN = [
        'id', 'tenant_id', 'surgery_id', 'trigger', 'reference_time', 'rule_set_version', 'input_snapshot',
        'input_snapshot_hash', 'status', 'overall_outcome', 'error_message', 'triggered_by', 'started_at',
        'completed_at', 'created_at', 'updated_at',
    ];

    private const OCCURRENCE = [
        'id', 'tenant_id', 'audit_run_id', 'finding_id', 'rule_key', 'rule_version', 'subject_key', 'outcome',
        'severity', 'expected_value', 'observed_value', 'delta_value', 'unit', 'potential_amount', 'currency',
        'evidence_refs', 'missing_inputs', 'explanation', 'input_fingerprint', 'created_at', 'updated_at',
    ];

    private const RESOLUTION = [
        'id', 'tenant_id', 'finding_id', 'resolution_type', 'justification', 'evidence_object_id',
        'input_fingerprint', 'status', 'proposed_by', 'reviewed_by', 'reviewed_at', 'created_at', 'updated_at',
    ];

    private const DECISION = [
        'id', 'tenant_id', 'finding_id', 'finding_resolution_id', 'decision', 'notes', 'reviewer_id',
        'decided_at', 'created_at',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->finding($this->resource);
    }

    private function finding(?Model $finding): ?array
    {
        return $this->only($finding, self::FINDING, [
            'surgery'          => $this->surgery(...),
            'last_run'         => $this->auditRun(...),
            'occurrences'      => fn (Collection $items) => $items->map(fn (Model $item) => $this->only($item, self::OCCURRENCE, [
                'audit_run' => $this->auditRun(...),
            ]))->all(),
            'resolutions'      => fn (Collection $items) => $items->map($this->resolution(...))->all(),
            'review_decisions' => fn (Collection $items) => $items->map($this->decision(...))->all(),
        ]);
    }

    private function auditRun(?Model $run): ?array
    {
        return $this->only($run, self::AUDIT_RUN);
    }

    protected function resolution(?Model $resolution): ?array
    {
        return $this->only($resolution, self::RESOLUTION, [
            'finding'  => $this->finding(...),
            'evidence' => $this->evidence(...),
            'proposer' => $this->actor(...),
            'reviewer' => $this->actor(...),
        ]);
    }

    protected function decision(?Model $decision): ?array
    {
        return $this->only($decision, self::DECISION, [
            'finding'    => $this->finding(...),
            'resolution' => $this->resolution(...),
            'reviewer'   => $this->actor(...),
        ]);
    }
}
