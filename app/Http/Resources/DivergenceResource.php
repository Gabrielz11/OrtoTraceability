<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

class DivergenceResource extends JsonResource
{
    /**
     * Chaves de `context` gravadas pelas regras de validação, pelo uso fora da autorização e
     * pelo seeder. Chave nova não sai até ser listada aqui. Registros antigos podem ter
     * `plano_saude`, que fica no banco e não é devolvido.
     */
    private const CONTEXT_KEYS = [
        'material_id', 'surgery_id', 'surgery_status', 'validade', 'status',
        'days_remaining', 'threshold_days', 'days_past',
        'authorization_id', 'stock_item_id', 'codigo_produto', 'autorizado', 'ja_utilizado',
        'kit_item_id', 'justificativa', 'justificativa_uso',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'materialId'      => $this->material_id,
            'surgeryId'       => $this->surgery_id,
            'ruleName'        => $this->rule_name,
            'severity'        => $this->severity,
            'message'         => $this->message,
            'context'         => $this->context === null
                ? null
                : Arr::only($this->context, self::CONTEXT_KEYS),
            'status'          => $this->status,
            'acknowledgedBy'  => $this->acknowledged_by,
            'acknowledgedAt'  => $this->acknowledged_at?->toISOString(),
            'occurredAt'      => $this->occurred_at?->toISOString(),
            'createdAt'       => $this->created_at?->toISOString(),
        ];
    }
}
