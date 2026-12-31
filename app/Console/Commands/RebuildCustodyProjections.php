<?php

namespace App\Console\Commands;

use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Application\Services\ProjectionRebuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RebuildCustodyProjections extends Command
{
    protected $signature   = 'custody:rebuild-projections {--tenant= : Id do tenant; sem a opção, todos os que têm eventos}';
    protected $description = 'Recria os saldos a partir dos eventos de custódia e confere o resultado.';

    public function handle(ProjectionRebuilder $rebuilder, CustodyLedgerService $ledger): int
    {
        $tenantIds = $this->option('tenant') !== null
            ? [(int) $this->option('tenant')]
            : DB::table('custody_events')->distinct()->pluck('tenant_id')->map(fn ($id) => (int) $id)->all();

        $failed = false;

        foreach ($tenantIds as $tenantId) {
            $result = $rebuilder->rebuild($tenantId);
            $this->info("Tenant {$tenantId}: {$result['buckets']} saldo(s) reconstruído(s).");

            foreach ($result['legacy_keys'] as $key) {
                $this->warn("Saldo de caso sem cirurgia (evento antigo): {$key}");
            }

            foreach ($result['ambiguous_serials'] as $serialId) {
                $this->warn("Série {$serialId} aparece em mais de um saldo; status não alterado.");
            }

            if (!$ledger->reconstructBalances($tenantId)['consistent']) {
                $this->error("Tenant {$tenantId}: os saldos não conferem com os eventos.");
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
