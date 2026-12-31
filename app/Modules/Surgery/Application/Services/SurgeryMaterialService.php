<?php

namespace App\Modules\Surgery\Application\Services;

use App\Modules\Material\Domain\Events\MaterialAllocatedToSurgery;
use App\Modules\Material\Domain\Events\MaterialUsed;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Domain\Events\MaterialLinkedToSurgery;
use App\Modules\Surgery\Domain\Events\MaterialUnlinkedFromSurgery;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Validation\Domain\Models\Divergence;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class SurgeryMaterialService
{
    /**
     * Link a material to a surgery (reserve it).
     *
     * Dispatches two events:
     *  - MaterialLinkedToSurgery (surgery perspective → audit on surgery)
     *  - MaterialAllocatedToSurgery (material perspective → lifecycle on material)
     *
     * @throws DomainException
     */
    public function linkMaterial(Surgery $surgery, Material $material): void
    {
        if ($material->status !== 'em_estoque') {
            throw new DomainException('Material não disponível para reserva.');
        }

        if ($material->isExpired()) {
            throw new DomainException('Não é possível vincular material vencido.');
        }

        DB::transaction(function () use ($surgery, $material) {
            $surgery->materials()->attach($material->id, ['acao' => 'reservado']);
            $material->update(['status' => 'reservado']);
        });

        $actorId   = auth()->id();
        $actorRole = auth()->user()->role ?? 'admin';
        $now       = now()->toISOString();
        $meta      = ['ip' => request()->ip()];

        // Surgery-side event (audit on surgery entity)
        Event::dispatch(new MaterialLinkedToSurgery(
            surgeryId:  $surgery->id,
            materialId: $material->id,
            actorId:    $actorId,
            actorRole:  $actorRole,
            occurredAt: $now,
            metadata:   $meta,
        ));

        // Material-side event (lifecycle on material entity)
        Event::dispatch(new MaterialAllocatedToSurgery(
            materialId: $material->id,
            surgeryId:  $surgery->id,
            actorId:    $actorId,
            actorRole:  $actorRole,
            occurredAt: $now,
            metadata:   $meta,
        ));
    }

    /**
     * Link a unit directly from StockItem (Estoque) to a surgery.
     * Reserves 1 unit from stock, creates a traceable Material record,
     * and checks whether the product is covered by the surgery's authorization.
     *
     * @throws DomainException
     */
    public function linkFromStock(Surgery $surgery, StockItem $stockItem): Material
    {
        if (in_array($surgery->status, ['cancelada', 'realizada'], true)) {
            throw new DomainException('Não é possível vincular materiais a uma cirurgia encerrada ou cancelada.');
        }

        if ($stockItem->status !== 'em_estoque' || $stockItem->quantidade <= 0) {
            throw new DomainException('Item de estoque sem saldo disponível para reserva.');
        }

        if ($stockItem->isExpired()) {
            throw new DomainException('Não é possível vincular um lote de estoque vencido.');
        }

        $stockItem->loadMissing('productTemplate');
        $product = $stockItem->productTemplate;

        if ($product?->tipo === 'implante_esteril' && $stockItem->validade === null) {
            throw new DomainException('Implante sem data de validade não pode ser vinculado à cirurgia.');
        }

        if ($product?->requer_lote && blank($stockItem->lote)) {
            throw new DomainException('Item sem lote não pode ser vinculado à cirurgia.');
        }

        $dentroAutorizacao = $this->checkAuthorizationCoverage($surgery, $product?->codigo, $product?->nome);

        $material = DB::transaction(function () use ($surgery, $stockItem, $product, $dentroAutorizacao) {
            $material = Material::create([
                'nome'         => $product?->nome ?? ('Item #' . $stockItem->id),
                'lote'         => $stockItem->lote,
                'numero_serie' => null,
                'validade'     => $stockItem->validade,
                'fabricante'   => $product?->fabricante ?? 'Não informado',
                'status'       => 'reservado',
                'observacoes'  => trim(implode(' | ', array_filter([
                    $product?->codigo ? 'Cód: ' . $product->codigo : null,
                    $stockItem->tamanho ? 'Tam: ' . $stockItem->tamanho : null,
                    $stockItem->numero_serie ? 'Série: ' . $stockItem->numero_serie : null,
                    'Origem: Estoque #' . $stockItem->id,
                ]))),
            ]);

            $surgery->materials()->attach($material->id, [
                'acao'               => 'reservado',
                'stock_item_id'      => $stockItem->id,
                'dentro_autorizacao' => $dentroAutorizacao,
            ]);

            if ($stockItem->quantidade > 1) {
                $stockItem->decrement('quantidade');
            } else {
                $stockItem->update([
                    'quantidade' => 0,
                    'status'     => 'reservado',
                ]);
            }

            return $material;
        });

        $actorId   = auth()->id();
        $actorRole = auth()->user()->role ?? 'admin';
        $now       = now()->toISOString();
        $meta      = [
            'ip'                 => request()->ip(),
            'stock_item_id'      => $stockItem->id,
            'dentro_autorizacao' => $dentroAutorizacao,
        ];

        Event::dispatch(new MaterialLinkedToSurgery(
            surgeryId:  $surgery->id,
            materialId: $material->id,
            actorId:    $actorId,
            actorRole:  $actorRole,
            occurredAt: $now,
            metadata:   $meta,
        ));

        Event::dispatch(new MaterialAllocatedToSurgery(
            materialId: $material->id,
            surgeryId:  $surgery->id,
            actorId:    $actorId,
            actorRole:  $actorRole,
            occurredAt: $now,
            metadata:   $meta,
        ));

        return $material;
    }

    /**
     * Unlink a material from a surgery (return to stock).
     *
     * @throws DomainException
     */
    public function unlinkMaterial(Surgery $surgery, Material $material): void
    {
        $pivot = $surgery->materials()
            ->where('material_item_id', $material->id)
            ->first()
            ?->pivot;

        if (!$pivot) {
            throw new DomainException('Material não está vinculado a esta cirurgia.');
        }

        if ($pivot->acao === 'usado') {
            throw new DomainException('Não é possível desvincular um material que já foi usado.');
        }

        DB::transaction(function () use ($surgery, $material, $pivot) {
            $surgery->materials()->detach($material->id);
            $material->update(['status' => 'em_estoque']);

            if (!empty($pivot->stock_item_id)) {
                $stockItem = StockItem::find($pivot->stock_item_id);
                if ($stockItem) {
                    $stockItem->increment('quantidade');
                    if ($stockItem->status === 'reservado') {
                        $stockItem->update(['status' => 'em_estoque']);
                    }
                }
            }
        });

        $actorId   = auth()->id();
        $actorRole = auth()->user()->role ?? 'admin';
        $now       = now()->toISOString();
        $meta      = ['ip' => request()->ip()];

        Event::dispatch(new MaterialUnlinkedFromSurgery(
            surgeryId:  $surgery->id,
            materialId: $material->id,
            actorId:    $actorId,
            actorRole:  $actorRole,
            occurredAt: $now,
            metadata:   $meta,
        ));
    }

    /**
     * Mark a material as used in a surgery.
     * Requires a medical disclaimer (justificativa_uso) when the item is outside
     * the insurance authorization.
     *
     * @throws DomainException
     */
    public function markAsUsed(Surgery $surgery, Material $material, ?string $justificativaUso = null): void
    {
        if ($surgery->status === 'cancelada') {
            throw new DomainException('Cirurgia cancelada. Não é possível usar materiais.');
        }

        $pivot = $surgery->materials()
            ->where('material_item_id', $material->id)
            ->first()
            ?->pivot;

        // Sem o pivot não há como saber se o material está na guia.
        if (!$pivot) {
            throw new DomainException('Material não está vinculado a esta cirurgia.');
        }

        $justificativa = $justificativaUso !== null ? trim($justificativaUso) : null;
        $foraDaGuia = $pivot->dentro_autorizacao !== null && !(bool) $pivot->dentro_autorizacao;

        if ($foraDaGuia && empty($justificativa)) {
            throw new DomainException('Este material está fora da autorização do convênio. Informe o disclaimer / justificativa médica para confirmar o uso.');
        }

        DB::transaction(function () use ($surgery, $material, $justificativa, $foraDaGuia) {
            $surgery->materials()->updateExistingPivot($material->id, [
                'acao'              => 'usado',
                'justificativa_uso' => $justificativa ?: null,
            ]);
            $material->update(['status' => 'implantado_usado']);

            if ($foraDaGuia) {
                Divergence::create([
                    'material_id' => $material->id,
                    'surgery_id'  => $surgery->id,
                    'rule_name'   => 'MaterialOutsideAuthorizationRule',
                    'severity'    => 'warning',
                    'message'     => 'Material utilizado fora da autorização do convênio com justificativa médica: ' . $justificativa,
                    'context'     => ['justificativa_uso' => $justificativa],
                    'status'      => 'open',
                    'occurred_at' => now(),
                ]);
            }
        });

        Event::dispatch(new MaterialUsed(
            materialId: $material->id,
            surgeryId:  $surgery->id,
            actorId:    auth()->id(),
            actorRole:  auth()->user()->role ?? 'admin',
            occurredAt: now()->toISOString(),
            metadata:   array_filter([
                'ip'                => request()->ip(),
                'justificativa_uso' => $justificativa,
                'fora_autorizacao'  => $foraDaGuia ?: null,
            ]),
        ));
    }

    /**
     * Checks if a product code/name is covered by the surgery's authorization.
     * Returns null when no authorization exists yet, true if covered, false otherwise.
     */
    private function checkAuthorizationCoverage(Surgery $surgery, ?string $codigo, ?string $nome): ?bool
    {
        $authorization = $surgery->authorization()->with('items')->first();

        if (!$authorization || $authorization->items->isEmpty()) {
            return null;
        }

        $codigoNorm = $codigo ? mb_strtolower(trim($codigo)) : null;
        $nomeNorm   = $nome ? mb_strtolower(trim($nome)) : null;

        foreach ($authorization->items as $authItem) {
            if (!$authItem->coberto) {
                continue;
            }

            if ($codigoNorm && $authItem->codigo_produto && mb_strtolower(trim($authItem->codigo_produto)) === $codigoNorm) {
                return true;
            }

            if ($nomeNorm && $authItem->descricao_produto && str_contains($nomeNorm, mb_strtolower(trim($authItem->descricao_produto)))) {
                return true;
            }
        }

        return false;
    }
}
