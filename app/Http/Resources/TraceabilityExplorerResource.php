<?php

namespace App\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Resposta JSON do Explorer. Só sai o que está listado aqui: coluna ou relação nova
 * não aparece na resposta até ser incluída. Da cirurgia e do usuário, apenas o que
 * identifica o caso e o responsável (sem paciente, médico, observações ou e-mail).
 */
class TraceabilityExplorerResource extends JsonResource
{
    private const SURGERY = ['id', 'data_hora', 'procedimento', 'hospital', 'status'];

    private const ACTOR = ['id', 'name'];

    private const PRODUCT = [
        'id', 'tenant_id', 'codigo', 'codigo_anvisa', 'udi_di', 'udi_issuing_agency', 'udi_required',
        'nome', 'fabricante', 'tipo', 'categoria', 'unidade_medida',
        'requer_numero_serie', 'requer_lote', 'ativo', 'created_at', 'updated_at',
    ];

    private const LOT = [
        'id', 'tenant_id', 'product_template_id', 'lot_code', 'expiry_date', 'status', 'created_at', 'updated_at',
    ];

    private const SERIALIZED_UNIT = [
        'id', 'tenant_id', 'product_template_id', 'device_lot_id', 'namespace', 'serial_number', 'status',
        'created_at', 'updated_at',
    ];

    private const ORGANIZATION = ['id', 'tenant_id', 'code', 'name', 'kind', 'active', 'created_at', 'updated_at'];

    private const LOCATION = [
        'id', 'tenant_id', 'organization_id', 'code', 'name', 'kind', 'active', 'created_at', 'updated_at',
    ];

    private const BALANCE = [
        'id', 'tenant_id', 'bucket_key', 'product_template_id', 'surgery_id', 'device_lot_id', 'serialized_unit_id',
        'location_id', 'custody_state', 'quantity', 'version', 'created_at', 'updated_at',
    ];

    private const MOVEMENT_LINE = [
        'id', 'tenant_id', 'custody_event_id', 'product_template_id', 'device_lot_id', 'serialized_unit_id',
        'quantity', 'uom', 'disposition', 'justification', 'created_at', 'updated_at',
    ];

    private const CUSTODY_EVENT = [
        'id', 'tenant_id', 'event_uuid', 'event_type', 'surgery_id', 'from_location_id', 'to_location_id',
        'occurred_at', 'recorded_at', 'actor_user_id', 'source_system', 'reason', 'correlation_id',
        'reversal_of_event_id', 'metadata', 'created_at', 'updated_at',
    ];

    private const FINDING = [
        'id', 'tenant_id', 'surgery_id', 'rule_key', 'subject_key', 'stable_key', 'current_status', 'last_outcome',
        'severity', 'last_run_id', 'last_input_fingerprint', 'reopened_count', 'created_at', 'updated_at',
    ];

    private const EVIDENCE = [
        'id', 'tenant_id', 'uuid', 'storage_disk', 'storage_key', 'original_filename', 'mime_type', 'byte_size',
        'sha256', 'version', 'supersedes_id', 'status', 'source_system', 'uploaded_by', 'metadata',
        'created_at', 'updated_at',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'query'              => $this->resource['query'],
            'type'               => $this->resource['type'],
            'found'              => $this->resource['found'],
            'lots'               => $this->each('lots', $this->lot(...)),
            'serialized_units'   => $this->each('serialized_units', $this->serializedUnit(...)),
            'balances'           => $this->each('balances', $this->balance(...)),
            'state_totals'       => $this->resource['state_totals'],
            'timeline'           => $this->each('timeline', $this->movementLine(...)),
            'impacted_surgeries' => $this->each('impacted_surgeries', $this->surgery(...)),
            'findings'           => $this->each('findings', $this->finding(...)),
            'evidences'          => $this->each('evidences', fn (Model $evidence) => $this->only($evidence, self::EVIDENCE)),
        ];
    }

    private function each(string $key, callable $map): Collection
    {
        return $this->resource[$key]->map(fn (Model $model) => $map($model))->values();
    }

    private function lot(?Model $lot): ?array
    {
        return $this->only($lot, self::LOT, ['product' => fn (?Model $product) => $this->only($product, self::PRODUCT)]);
    }

    private function serializedUnit(?Model $unit): ?array
    {
        return $this->only($unit, self::SERIALIZED_UNIT, [
            'product' => fn (?Model $product) => $this->only($product, self::PRODUCT),
            'lot'     => $this->lot(...),
        ]);
    }

    private function location(?Model $location): ?array
    {
        return $this->only($location, self::LOCATION, [
            'organization' => fn (?Model $organization) => $this->only($organization, self::ORGANIZATION),
        ]);
    }

    private function surgery(?Model $surgery): ?array
    {
        return $this->only($surgery, self::SURGERY);
    }

    private function balance(Model $balance): array
    {
        return $this->only($balance, self::BALANCE, [
            'product'         => fn (?Model $product) => $this->only($product, self::PRODUCT),
            'lot'             => $this->lot(...),
            'serialized_unit' => $this->serializedUnit(...),
            'location'        => $this->location(...),
            'surgery'         => $this->surgery(...),
        ]);
    }

    private function movementLine(Model $line): array
    {
        return $this->only($line, self::MOVEMENT_LINE, [
            'custody_event'   => $this->custodyEvent(...),
            'product'         => fn (?Model $product) => $this->only($product, self::PRODUCT),
            'lot'             => $this->lot(...),
            'serialized_unit' => $this->serializedUnit(...),
        ]);
    }

    private function custodyEvent(?Model $event): ?array
    {
        return $this->only($event, self::CUSTODY_EVENT, [
            'from_location' => $this->location(...),
            'to_location'   => $this->location(...),
            'surgery'       => $this->surgery(...),
            'actor'         => fn (?Model $actor) => $this->only($actor, self::ACTOR),
        ]);
    }

    private function finding(Model $finding): array
    {
        return $this->only($finding, self::FINDING, ['surgery' => $this->surgery(...)]);
    }

    /**
     * Campos listados que o model carregou, mais as relações listadas que já estão em memória
     * (nenhuma consulta nova).
     *
     * @param  list<string>  $fields
     * @param  array<string, callable>  $relations  chave JSON (snake_case) => serializador
     */
    private function only(?Model $model, array $fields, array $relations = []): ?array
    {
        if ($model === null) {
            return null;
        }

        $data = array_intersect_key($model->attributesToArray(), array_flip($fields));

        foreach ($relations as $key => $map) {
            $relation = Str::camel($key);

            if ($model->relationLoaded($relation)) {
                $data[$key] = $map($model->getRelation($relation));
            }
        }

        return $data;
    }
}
