<?php

namespace App\Modules\Authorization\Application\Services;

use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AuthorizationService
{
    public function store(Surgery $surgery, array $data, array $items = []): Authorization
    {
        return DB::transaction(function () use ($surgery, $data, $items) {
            $nextRevision = ((int) Authorization::where('surgery_id', $surgery->id)->max('revision')) + 1;

            $authorization = Authorization::create(array_merge([
                'document_state'      => 'draft',
                'completeness_status' => 'unknown',
                'source_system'       => 'manual',
            ], $data, [
                'surgery_id'     => $surgery->id,
                'revision'       => $nextRevision,
                'registrado_por' => auth()->id(),
            ]));

            foreach ($items as $item) {
                AuthorizationItem::create(array_merge($item, [
                    'authorization_id' => $authorization->id,
                ]));
            }

            return $authorization->load('items');
        });
    }

    public function update(Authorization $authorization, array $data): Authorization
    {
        if (!$authorization->isEditable()) {
            throw new DomainException('Autorização confirmada não pode ser editada diretamente. Crie uma nova revisão (BR-011).');
        }

        $authorization->update($data);
        return $authorization;
    }

    public function addItem(Authorization $authorization, array $itemData): AuthorizationItem
    {
        if (!$authorization->isEditable()) {
            throw new DomainException('Não é possível alterar itens de uma autorização confirmada. Crie uma nova revisão (BR-011).');
        }

        return AuthorizationItem::create(array_merge($itemData, [
            'authorization_id' => $authorization->id,
        ]));
    }

    public function removeItem(AuthorizationItem $item): void
    {
        // A guia é filtrada por tenant: não encontrada é recusa, nunca permissão.
        $authorization = $item->authorization;
        if (!$authorization) {
            throw new DomainException('Autorização do item não encontrada.');
        }

        if (!$authorization->isEditable()) {
            throw new DomainException('Não é possível remover itens de uma autorização confirmada. Crie uma nova revisão (BR-011).');
        }

        $item->delete();
    }

    /**
     * Confirms a draft authorization revision (becomes immutable).
     */
    public function confirm(
        Authorization $authorization,
        string $completenessStatus = 'complete',
        ?Carbon $effectiveAt = null
    ): Authorization {
        if (!$authorization->isEditable()) {
            throw new DomainException('Somente autorizações em rascunho podem ser confirmadas.');
        }

        if (!in_array($completenessStatus, ['complete', 'incomplete', 'unknown', 'not_applicable'], true)) {
            throw new DomainException("Estado de completude inválido: {$completenessStatus}.");
        }

        $now = now()->utc();
        $authorization->update([
            'document_state'      => 'confirmed',
            'completeness_status' => $completenessStatus,
            'effective_at'        => ($effectiveAt ?? $authorization->effective_at ?? $now)->utc(),
            'confirmed_at'        => $now,
            'confirmed_by'        => auth()->id(),
        ]);

        return $authorization->fresh('items');
    }

    /**
     * Creates a new confirmed revision superseding the previous one without mutating history (AT-08, BR-011).
     */
    public function createRevision(
        Authorization $previous,
        array $data,
        array $items,
        string $reason,
        string $completenessStatus = 'complete',
        ?Carbon $effectiveAt = null
    ): Authorization {
        if (trim($reason) === '') {
            throw new DomainException('Motivo da revisão de autorização é obrigatório (BR-015).');
        }

        return DB::transaction(function () use ($previous, $data, $items, $reason, $completenessStatus, $effectiveAt) {
            $now = now()->utc();
            $nextRevision = ((int) Authorization::where('surgery_id', $previous->surgery_id)->max('revision')) + 1;

            if ($previous->document_state === 'confirmed') {
                $previous->update(['document_state' => 'superseded']);
            }

            $newAuth = Authorization::create(array_merge([
                'plano_saude'          => $previous->plano_saude,
                'codigo_autorizacao'   => $previous->codigo_autorizacao,
                'data_autorizacao'     => $previous->data_autorizacao,
                'validade_autorizacao' => $previous->validade_autorizacao,
                'status'               => 'recebida',
                'source_system'        => $previous->source_system ?? 'manual',
            ], $data, [
                'surgery_id'          => $previous->surgery_id,
                'revision'            => $nextRevision,
                'supersedes_id'       => $previous->id,
                'document_state'      => 'confirmed',
                'completeness_status' => $completenessStatus,
                'effective_at'        => ($effectiveAt ?? $now)->utc(),
                'confirmed_at'        => $now,
                'confirmed_by'        => auth()->id(),
                'registrado_por'      => auth()->id(),
                'revision_reason'     => $reason,
            ]));

            foreach ($items as $item) {
                AuthorizationItem::create(array_merge($item, [
                    'authorization_id' => $newAuth->id,
                ]));
            }

            return $newAuth->load('items');
        });
    }

    /**
     * Resolves the effective confirmed authorization at a given point in time (snapshot).
     * Returns UNKNOWN if missing, unconfirmed, or incomplete (never treats missing as zero — AT-09, BR-014).
     *
     * @return array{outcome:string, authorization:?Authorization, missing_inputs:array<int,string>}
     */
    public function resolveEffectiveAuthorization(Surgery $surgery, ?Carbon $asOf = null): array
    {
        $query = Authorization::with('items')
            ->where('surgery_id', $surgery->id)
            ->whereIn('document_state', ['confirmed', 'superseded']);

        if ($asOf !== null) {
            $query->where('effective_at', '<=', $asOf->copy()->utc());
        }

        $effective = $query
            ->orderByDesc('effective_at')
            ->orderByDesc('revision')
            ->first();

        if (!$effective) {
            return [
                'outcome'        => 'UNKNOWN',
                'authorization'  => null,
                'missing_inputs' => ['confirmed_authorization_revision'],
            ];
        }

        if ($effective->completeness_status === 'not_applicable') {
            return [
                'outcome'        => 'NOT_APPLICABLE',
                'authorization'  => $effective,
                'missing_inputs' => [],
            ];
        }

        if ($effective->completeness_status !== 'complete') {
            return [
                'outcome'        => 'UNKNOWN',
                'authorization'  => $effective,
                'missing_inputs' => ['authorization_completeness:' . $effective->completeness_status],
            ];
        }

        return [
            'outcome'        => 'COMPLETE',
            'authorization'  => $effective,
            'missing_inputs' => [],
        ];
    }

    public function marcarRecebida(Authorization $authorization, string $codigo, ?string $observacoes = null): void
    {
        $authorization->update([
            'status'             => 'recebida',
            'codigo_autorizacao' => $codigo,
            'data_autorizacao'   => now(),
            'observacoes'        => $observacoes,
        ]);
    }
}
