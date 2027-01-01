<?php

namespace App\Modules\Stock\Application\Services;

use App\Modules\Stock\Domain\Events\StockItemReceived;
use App\Modules\Stock\Domain\Exceptions\StockReceiptRefused;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Application\Services\LocationProvisioner;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\MovementLine;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** Entrada de material no almoxarifado: lote, série e recebimento no ledger, em uma transação. */
class StockReceiptService
{
    private const OPERATION = 'stock.receipt';

    public function __construct(
        private readonly CustodyLedgerService $ledger,
        private readonly LocationProvisioner $locations,
    ) {}

    /**
     * @param array{lote?:?string, numero_serie?:?string, validade?:?string, tamanho?:?string, quantidade:int|string} $data
     */
    public function receive(ProductTemplate $product, array $data, ?string $idempotencyKey = null): CustodyEvent
    {
        $entry = $this->normalize($data);

        return $this->once($product, $idempotencyKey, ['product_template_id' => $product->id] + $entry, function () use ($product, $entry) {
            [$lot, $unit] = $this->identify($product, $entry);

            // TRANSICAO: remover na etapa 6B
            $item = $this->saveStockItem($product, $entry, $lot, $unit);

            $event = $this->record($product, $item, $entry['quantidade'], $lot, $unit, 'Entrada de material', 'manual');

            Event::dispatch(new StockItemReceived(
                stockItemId: $item->id,
                actorId:     auth()->id(),
                actorRole:   auth()->user()->role,
                occurredAt:  now()->toISOString(),
                metadata:    ['ip' => request()->ip()],
            ));

            return $event;
        });
    }

    /** Carga inicial: registra no ledger um item que só existe no controle antigo. */
    public function backfill(StockItem $item): CustodyEvent
    {
        $product = ProductTemplate::forTenant((int) $item->tenant_id)->find($item->product_template_id)
            ?? throw new StockReceiptRefused('product_template_id', 'o produto não pertence ao tenant do item.');

        $entry = $this->normalize([
            'lote'         => $item->lote,
            'numero_serie' => $item->numero_serie,
            'validade'     => self::losesExpiry($item) ? null : $item->validade?->toDateString(),
            'quantidade'   => $item->quantidade,
        ]);

        // Só o id: a quantidade do item pode mudar depois da carga, e ele não entra de novo.
        return $this->once($product, "backfill-stock-item-{$item->id}", ['stock_item_id' => $item->id], function () use ($product, $item, $entry) {
            [$lot, $unit] = $this->identify($product, $entry);

            return $this->record($product, $item, $entry['quantidade'], $lot, $unit, 'Carga inicial do estoque', 'backfill');
        });
    }

    /** O item já tem recebimento, pela tela ou por uma carga anterior. */
    public function alreadyReceived(StockItem $item): bool
    {
        return CustodyEvent::forTenant((int) $item->tenant_id)
            ->where('event_type', 'receipt')
            ->where('correlation_id', self::correlationId($item))
            ->exists();
    }

    /** Item antigo com validade e sem lote: entra no ledger sem a validade, que não tem onde ficar. */
    public static function losesExpiry(StockItem $item): bool
    {
        return $item->validade !== null && Str::trim((string) $item->lote) === '';
    }

    private static function correlationId(StockItem $item): string
    {
        return "stock-item-{$item->id}";
    }

    private function once(ProductTemplate $product, ?string $key, array $payload, callable $callback): CustodyEvent
    {
        return $this->ledger->forTenant((int) $product->tenant_id)
            ->once(self::OPERATION, $key, $payload, fn () => [$callback()])[0];
    }

    private function record(ProductTemplate $product, StockItem $item, int $quantity, ?DeviceLot $lot, ?SerializedUnit $unit, string $reason, string $source): CustodyEvent
    {
        return $this->ledger->forTenant((int) $product->tenant_id)->recordReceipt(
            $this->locations->base((int) $product->tenant_id)['warehouse'],
            [[
                'product_template_id' => $product->id,
                'device_lot_id'       => $lot?->id,
                'serialized_unit_id'  => $unit?->id,
                'quantity'            => $quantity,
            ]],
            reason: $reason,
            sourceSystem: $source,
            correlationId: self::correlationId($item),
        );
    }

    /** @return array{lote:?string, numero_serie:?string, validade:?string, tamanho:?string, quantidade:int} */
    private function normalize(array $data): array
    {
        $text = fn (string $field) => Str::trim((string) ($data[$field] ?? '')) ?: null;

        return [
            'lote'         => $text('lote'),
            'numero_serie' => $text('numero_serie'),
            'validade'     => $text('validade') !== null ? Carbon::parse($text('validade'))->toDateString() : null,
            'tamanho'      => $text('tamanho'),
            'quantidade'   => (int) $data['quantidade'],
        ];
    }

    /** @return array{0:?DeviceLot, 1:?SerializedUnit} */
    private function identify(ProductTemplate $product, array $entry): array
    {
        if ($entry['quantidade'] < 1) {
            throw new StockReceiptRefused('quantidade', 'A quantidade deve ser maior que zero.');
        }
        if ($entry['numero_serie'] === null && $product->requer_numero_serie) {
            throw new StockReceiptRefused('numero_serie', 'Este produto exige o número de série.');
        }
        if ($entry['lote'] === null && ($product->requer_lote || $entry['numero_serie'] !== null)) {
            throw new StockReceiptRefused('lote', $entry['numero_serie'] !== null ? 'Item com número de série exige o lote.' : 'Este produto exige o lote.');
        }
        if ($entry['numero_serie'] !== null && $entry['quantidade'] !== 1) {
            throw new StockReceiptRefused('quantidade', 'Item com número de série entra com quantidade 1.');
        }

        // O ledger guarda a validade no lote: sem ele, a data informada se perderia.
        if ($entry['validade'] !== null && $entry['lote'] === null) {
            throw new StockReceiptRefused('lote', 'Para registrar a validade, informe o lote.');
        }

        $lot = $entry['lote'] !== null ? $this->lot($product, $entry) : null;

        return [$lot, $entry['numero_serie'] !== null ? $this->unit($product, $lot, $entry['numero_serie']) : null];
    }

    private function lot(ProductTemplate $product, array $entry): DeviceLot
    {
        $key = ['tenant_id' => $product->tenant_id, 'product_template_id' => $product->id, 'lot_code' => $entry['lote']];
        $this->ensureRow('device_lots', $key, ['expiry_date' => $entry['validade'], 'status' => 'active']);
        $lot = DeviceLot::forTenant((int) $product->tenant_id)->where($key)->lockForUpdate()->firstOrFail();

        $known = $lot->expiry_date?->toDateString();
        $informed = $entry['validade'];

        if ($informed !== null && $known !== null && $informed !== $known) {
            throw new StockReceiptRefused('validade', "O lote '{$lot->lot_code}' já está registrado com a validade {$lot->expiry_date->format('d/m/Y')}.");
        }
        // O lote entrou antes sem a validade: passa a ter a que foi informada agora.
        if ($informed !== null && $known === null) {
            $lot->update(['expiry_date' => $informed]);
        }

        return $lot;
    }

    private function unit(ProductTemplate $product, DeviceLot $lot, string $serial): SerializedUnit
    {
        $key = ['tenant_id' => $product->tenant_id, 'product_template_id' => $product->id, 'namespace' => 'manufacturer', 'serial_number' => $serial];
        $this->ensureRow('serialized_units', $key, ['device_lot_id' => $lot->id, 'status' => 'available']);
        $unit = SerializedUnit::forTenant((int) $product->tenant_id)->where($key)->lockForUpdate()->firstOrFail();

        if (BalanceProjection::forTenant((int) $product->tenant_id)->where('serialized_unit_id', $unit->id)->where('quantity', '>', 0)->exists()) {
            throw new StockReceiptRefused('numero_serie', "A série '{$unit->serial_number}' já deu entrada.");
        }
        // Entrada anterior estornada, por exemplo por lote errado. Os movimentos antigos guardam o lote de então.
        if ((int) $unit->device_lot_id !== $lot->id) {
            $unit->update(['device_lot_id' => $lot->id]);
        }

        return $unit;
    }

    /**
     * Cria a linha se ela não existir e, nos dois casos, fica com o lock dela. Não lê antes de gravar: no MySQL,
     * a leitura fixaria a visão da transação, e quem perdesse a corrida não veria o que o outro pedido gravou.
     */
    private function ensureRow(string $table, array $key, array $values): void
    {
        $now = now();
        DB::table($table)->upsert([$key + $values + ['created_at' => $now, 'updated_at' => $now]], array_keys($key), ['tenant_id']);
    }

    // TRANSICAO: remover na etapa 6B
    private function saveStockItem(ProductTemplate $product, array $entry, ?DeviceLot $lot, ?SerializedUnit $unit): StockItem
    {
        $values = ['lote' => $lot?->lot_code, 'validade' => $lot?->expiry_date, 'tamanho' => $entry['tamanho'], 'quantidade' => $entry['quantidade']];
        $existing = $unit ? StockItem::withTrashed()->where('product_template_id', $product->id)->where('numero_serie', $unit->serial_number)->first() : null;

        if ($existing === null) {
            return $product->stockItems()->create($values + ['numero_serie' => $unit?->serial_number, 'status' => 'em_estoque']);
        }

        // Só a entrada estornada reaproveita o item: a série é única no controle antigo.
        if ($existing->trashed() || $existing->status !== 'em_estoque' || !MovementLine::where('serialized_unit_id', $unit->id)->exists()) {
            throw new StockReceiptRefused('numero_serie', "A série '{$unit->serial_number}' já está cadastrada no estoque.");
        }
        $existing->update($values);

        return $existing;
    }
}
