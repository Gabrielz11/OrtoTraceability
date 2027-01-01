<?php

namespace App\Console\Commands;

use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Application\Services\StockReceiptService;
use App\Modules\Stock\Domain\Models\StockItem;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillStock extends Command
{
    protected $signature = 'custody:backfill-stock
        {--tenant= : Id do tenant; sem a opção, todos}
        {--dry-run : Mostra o resultado sem gravar nada}';

    protected $description = 'Registra no ledger, uma única vez, os itens em estoque ou reservados do controle antigo.';

    public function handle(StockReceiptService $receipts): int
    {
        $tenantId = $this->option('tenant');

        if ($tenantId !== null && !Tenant::whereKey($tenantId)->exists()) {
            $this->error("Tenant {$tenantId} não encontrado.");

            return self::FAILURE;
        }

        $items = StockItem::whereIn('status', ['em_estoque', 'reservado'])
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId));

        if (!$this->option('dry-run')) {
            $this->load($items->lazyById(200), $receipts, 'registrada(s)');

            return self::SUCCESS;
        }

        // A simulação é a própria carga, desfeita no fim: acusa as mesmas recusas, como validades diferentes no lote.
        DB::beginTransaction();
        try {
            $this->load($items->lazyById(200), $receipts, 'a registrar');
        } finally {
            DB::rollBack();
        }

        return self::SUCCESS;
    }

    private function load(iterable $items, StockReceiptService $receipts, string $verb): void
    {
        $loaded = $repeated = $skipped = 0;

        foreach ($items as $item) {
            if ($item->tenant_id === null) {
                $this->warn("Item {$item->id} ignorado: sem tenant.");
                $skipped++;
                continue;
            }
            if ($receipts->alreadyReceived($item)) {
                $repeated++;
                continue;
            }

            try {
                $receipts->backfill($item);
                $loaded++;
                if (StockReceiptService::losesExpiry($item)) {
                    $this->warn("Item {$item->id}: sem lote, a validade {$item->validade->format('d/m/Y')} não vai para o ledger.");
                }
            } catch (DomainException $e) {
                $this->warn("Item {$item->id} ignorado: {$e->getMessage()}");
                $skipped++;
            }
        }

        $this->info("{$loaded} entrada(s) {$verb}, {$repeated} já no ledger, {$skipped} ignorada(s).");
    }
}
