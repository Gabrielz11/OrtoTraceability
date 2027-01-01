<?php

namespace App\Modules\Authorization\Application\Services;

use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\CatalogCodeIndex;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AuthorizationService
{
    private const ATTEMPTS = 3;

    private const COMPLETENESS = ['complete', 'incomplete', 'unknown', 'not_applicable'];

    public function __construct(
        private readonly SecurityAuditService $securityAudit,
    ) {}

    public function store(Surgery $surgery, array $data, array $items = []): Authorization
    {
        return $this->withSurgeryLock((int) $surgery->tenant_id, $surgery->id, function () use ($surgery, $data, $items) {
            $authorization = Authorization::create(array_merge([
                'document_state'      => 'draft',
                'completeness_status' => 'unknown',
                'source_system'       => 'manual',
            ], $data, [
                'surgery_id'     => $surgery->id,
                'revision'       => $this->nextRevision($surgery->id),
                'registrado_por' => auth()->id(),
            ]));

            $this->createItems($authorization, $items);
            $this->record('authorization.created', $authorization);

            return $authorization->load('items');
        });
    }

    public function update(Authorization $authorization, array $data): Authorization
    {
        return $this->withAuthorizationLock($authorization, function (Authorization $locked) use ($data) {
            $this->assertDraft($locked, 'Autorização confirmada não pode ser editada diretamente. Crie uma nova revisão (BR-011).');

            $locked->update($data);
            $this->record('authorization.updated', $locked, ['fields' => array_keys($locked->getChanges())]);

            return $locked;
        });
    }

    public function addItem(Authorization $authorization, array $itemData): AuthorizationItem
    {
        return $this->withAuthorizationLock($authorization, function (Authorization $locked) use ($itemData) {
            $this->assertDraft($locked, 'Não é possível alterar itens de uma autorização confirmada. Crie uma nova revisão (BR-011).');

            $item = AuthorizationItem::create($this->itemAttributes($locked, $itemData));
            $this->record('authorization.item_added', $locked, ['item_id' => $item->id]);

            return $item;
        });
    }

    public function removeItem(AuthorizationItem $item): void
    {
        // A guia é filtrada por tenant: não encontrada é recusa, nunca permissão.
        $authorization = $item->authorization
            ?? throw new DomainException('Autorização do item não encontrada.');

        $this->withAuthorizationLock($authorization, function (Authorization $locked) use ($item) {
            $this->assertDraft($locked, 'Não é possível remover itens de uma autorização confirmada. Crie uma nova revisão (BR-011).');

            $item->delete();
            $this->record('authorization.item_removed', $locked, ['item_id' => $item->id]);
        });
    }

    /** Tira do fluxo um rascunho que não vai ser confirmado. O número da revisão não é reaproveitado. */
    public function discard(Authorization $authorization, string $reason): Authorization
    {
        $reason = $this->requireReason($reason, 'Informe o motivo do descarte.');

        return $this->withAuthorizationLock($authorization, function (Authorization $locked) use ($reason) {
            $this->assertDraft($locked, 'Somente autorizações em rascunho podem ser descartadas.');

            $locked->update(['document_state' => 'voided', 'revision_reason' => $reason]);
            $this->record('authorization.discarded', $locked);

            return $locked;
        });
    }

    /**
     * Confirma um rascunho, que passa a ser imutável. Se já houver guia vigente, ela é substituída:
     * exige motivo e perfil admin.
     */
    public function confirm(
        Authorization $authorization,
        string $completenessStatus = 'complete',
        ?Carbon $effectiveAt = null,
        ?string $reason = null
    ): Authorization {
        $this->assertCompleteness($completenessStatus);

        return $this->withAuthorizationLock($authorization, function (Authorization $locked) use ($completenessStatus, $effectiveAt, $reason) {
            $this->assertDraft($locked, 'Somente autorizações em rascunho podem ser confirmadas.');
            $this->assertHasItems($completenessStatus, $locked->items()->exists());

            $history = $this->confirmedHistory($locked->surgery_id);
            $current = $history->firstWhere('document_state', 'confirmed');

            if ($current) {
                $this->assertMayReplace();

                if ($locked->revision < $history->max('revision')) {
                    throw new DomainException('Este rascunho é mais antigo que a autorização vigente e não pode ser confirmado.');
                }

                $reason = $this->requireReason($reason);
            }

            $now = now()->utc();
            $effectiveAt = $this->resolveEffectiveAt($effectiveAt ?? $locked->effective_at, $now, $history);

            // A vigente sai antes: o banco aceita uma só confirmada por cirurgia.
            $current?->update(['document_state' => 'superseded']);
            $locked->update([
                'document_state'      => 'confirmed',
                'completeness_status' => $completenessStatus,
                'effective_at'        => $effectiveAt,
                'confirmed_at'        => $now,
                'confirmed_by'        => auth()->id(),
            ] + ($current ? ['supersedes_id' => $current->id, 'revision_reason' => $reason] : []));

            $this->record('authorization.confirmed', $locked, ['supersedes_id' => $current?->id]);

            return $locked->fresh('items');
        });
    }

    /**
     * Substitui a guia vigente por uma nova revisão já confirmada, sem alterar o conteúdo da anterior (AT-08, BR-011).
     */
    public function createRevision(
        Authorization $previous,
        array $data,
        array $items,
        string $reason,
        string $completenessStatus = 'complete',
        ?Carbon $effectiveAt = null
    ): Authorization {
        $this->assertCompleteness($completenessStatus);
        $reason = $this->requireReason($reason);
        $this->assertHasItems($completenessStatus, $items !== []);

        return $this->withAuthorizationLock($previous, function (Authorization $current) use ($data, $items, $reason, $completenessStatus, $effectiveAt) {
            $this->assertMayReplace();

            if ($current->document_state !== 'confirmed') {
                throw new DomainException('Somente a autorização vigente pode ser revisada.');
            }

            $now = now()->utc();
            $effectiveAt = $this->resolveEffectiveAt($effectiveAt, $now, $this->confirmedHistory($current->surgery_id));

            $current->update(['document_state' => 'superseded']);
            $revision = Authorization::create(array_merge([
                'plano_saude'          => $current->plano_saude,
                'codigo_autorizacao'   => $current->codigo_autorizacao,
                'data_autorizacao'     => $current->data_autorizacao,
                'validade_autorizacao' => $current->validade_autorizacao,
                'status'               => 'recebida',
                'source_system'        => $current->source_system ?? 'manual',
            ], $data, [
                'surgery_id'          => $current->surgery_id,
                'revision'            => $this->nextRevision($current->surgery_id),
                'supersedes_id'       => $current->id,
                'document_state'      => 'confirmed',
                'completeness_status' => $completenessStatus,
                'effective_at'        => $effectiveAt,
                'confirmed_at'        => $now,
                'confirmed_by'        => auth()->id(),
                'registrado_por'      => auth()->id(),
                'revision_reason'     => $reason,
            ]));

            $this->createItems($revision, $items);
            $this->record('authorization.revised', $revision, ['supersedes_id' => $current->id]);

            return $revision->load('items');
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

    /**
     * Ordem de locks do ledger: tenant compartilhado e depois a cirurgia. O tenant vem antes porque a FK de
     * `authorizations.tenant_id` o bloquearia no insert, já com a cirurgia presa.
     *
     * As leituras seguintes não precisam bloquear: nesta transação o snapshot do MySQL só nasce depois dos
     * locks. As tentativas só valem quando esta é a transação mais externa.
     */
    private function withSurgeryLock(int $tenantId, int $surgeryId, Closure $callback): mixed
    {
        return DB::transaction(function () use ($tenantId, $surgeryId, $callback) {
            Tenant::whereKey($tenantId)->sharedLock()->first();

            if (!Surgery::whereKey($surgeryId)->lockForUpdate()->first()) {
                throw new DomainException('Cirurgia não encontrada.');
            }

            return $callback();
        }, self::ATTEMPTS);
    }

    /** O estado recebido em memória pode estar velho; o callback recebe a guia relida sob lock. */
    private function withAuthorizationLock(Authorization $authorization, Closure $callback): mixed
    {
        return $this->withSurgeryLock((int) $authorization->tenant_id, $authorization->surgery_id, fn () => $callback(
            Authorization::whereKey($authorization->id)->lockForUpdate()->first()
                ?? throw new DomainException('Autorização não encontrada.')
        ));
    }

    private function nextRevision(int $surgeryId): int
    {
        return ((int) Authorization::where('surgery_id', $surgeryId)->max('revision')) + 1;
    }

    /** @return Collection<int, Authorization> */
    private function confirmedHistory(int $surgeryId): Collection
    {
        return Authorization::where('surgery_id', $surgeryId)
            ->whereIn('document_state', ['confirmed', 'superseded'])
            ->get();
    }

    /**
     * Entre a vigência mais recente já registrada e agora: fora disso, a consulta por vigência
     * continuaria devolvendo a guia anterior. Comparado em segundos, a precisão da coluna.
     */
    private function resolveEffectiveAt(?Carbon $requested, Carbon $now, Collection $history): Carbon
    {
        $effectiveAt = ($requested ?? $now)->copy()->utc()->startOfSecond();
        $latest = $history->max('effective_at');

        if ($effectiveAt->gt($now) || ($latest && $effectiveAt->lt($latest))) {
            throw new DomainException('Data de vigência inválida: não pode ser futura nem anterior à vigência da autorização atual.');
        }

        return $effectiveAt;
    }

    private function assertDraft(Authorization $authorization, string $message): void
    {
        if (!$authorization->isEditable()) {
            throw new DomainException($message);
        }
    }

    private function assertCompleteness(string $completenessStatus): void
    {
        if (!in_array($completenessStatus, self::COMPLETENESS, true)) {
            throw new DomainException("Estado de completude inválido: {$completenessStatus}.");
        }
    }

    /** CLI e filas não têm usuário autenticado e não são restringidas, como em BelongsToTenant. */
    private function assertMayReplace(): void
    {
        if (auth()->hasUser() && auth()->user()->role !== 'admin') {
            throw new AuthorizationException('Somente administradores substituem a autorização vigente.');
        }
    }

    /** Sem itens, uma guia "completa" diria que nada foi autorizado, e todo consumo viraria excesso. */
    private function assertHasItems(string $completenessStatus, bool $hasItems): void
    {
        if ($completenessStatus === 'complete' && !$hasItems) {
            throw new DomainException('Para confirmar como completa, a autorização precisa de ao menos um item.');
        }
    }

    private function requireReason(?string $reason, string $message = 'Motivo da substituição da autorização vigente é obrigatório (BR-015).'): string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new DomainException($message);
        }

        return $reason;
    }

    private function createItems(Authorization $authorization, array $items): void
    {
        foreach ($items as $item) {
            AuthorizationItem::create($this->itemAttributes($authorization, $item));
        }
    }

    /**
     * Com produto, código e descrição vêm sempre do catálogo, qualquer que seja o enviado. Sem produto,
     * o código de um produto do catálogo é recusado: o item pareceria mapeado sem estar.
     */
    private function itemAttributes(Authorization $authorization, array $item): array
    {
        if (!empty($item['product_template_id'])) {
            $product = ProductTemplate::where('tenant_id', $authorization->tenant_id)->find($item['product_template_id'])
                ?? throw new DomainException('Produto não encontrado no catálogo.');

            $item['codigo_produto'] = $product->codigo;
            $item['descricao_produto'] = $product->nome;
        } elseif (!empty($item['codigo_produto'])
            && CatalogCodeIndex::forTenant((int) $authorization->tenant_id)->contains($item['codigo_produto'])) {
            throw new DomainException("O código {$item['codigo_produto']} é de um produto do catálogo. Escolha o produto na lista.");
        }

        return array_merge($item, ['authorization_id' => $authorization->id]);
    }

    /** Só referências e nomes de campos: plano de saúde, motivo e observações não entram na trilha. */
    private function record(string $action, Authorization $authorization, array $payload = []): void
    {
        $this->securityAudit->record(
            stream: 'authorization',
            action: $action,
            subjectType: 'authorization',
            subjectId: (string) $authorization->id,
            payload: $payload + [
                'surgery_id'          => $authorization->surgery_id,
                'revision'            => $authorization->revision,
                'document_state'      => $authorization->document_state,
                'completeness_status' => $authorization->completeness_status,
            ],
            tenantId: (int) $authorization->tenant_id,
        );
    }
}
