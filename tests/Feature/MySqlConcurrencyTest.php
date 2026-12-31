<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * AT-05: Teste de concorrência real com conexões MySQL independentes na instância dedicada mysql_test.
 * Não usa RefreshDatabase transacional para que processos PHP paralelos enxerguem e disputem locks InnoDB reais.
 */
class MySqlConcurrencyTest extends TestCase
{
    private function isDedicatedMysqlTest(): bool
    {
        return config('database.default') === 'mysql'
            && config('database.connections.mysql.database') === 'ortotraceability_test'
            && config('database.connections.mysql.username') === 'test_runner'
            && (string) config('database.connections.mysql.port') === '3307';
    }

    private function childEnv(): array
    {
        return array_merge($_ENV, $_SERVER, [
            'APP_ENV'       => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST'       => '127.0.0.1',
            'DB_PORT'       => '3307',
            'DB_DATABASE'   => 'ortotraceability_test',
            'DB_USERNAME'   => 'test_runner',
            'DB_PASSWORD'   => 'test_password',
            'CACHE_STORE'   => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null',
        ]);
    }

    public function test_at05_concurrent_dispatch_and_idempotency_on_dedicated_mysql(): void
    {
        if (!$this->isDedicatedMysqlTest()) {
            $this->markTestSkipped('AT-05 requer execução via: php artisan test -c phpunit.mysql.xml');
        }

        // Validação explícita de ambiente antes de migrate:fresh no banco descartável
        $this->assertSame('ortotraceability_test', config('database.connections.mysql.database'));
        $this->assertSame('test_runner', config('database.connections.mysql.username'));
        $this->assertSame('3307', (string) config('database.connections.mysql.port'));

        Artisan::call('migrate:fresh', ['--force' => true]);

        $tenant = Tenant::ensureDefault();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $this->actingAs($user);

        $org = Organization::create(['code' => 'CONC-D1', 'name' => 'Distribuidor Concorrência', 'kind' => 'distributor']);
        $warehouse = Location::create(['organization_id' => $org->id, 'code' => 'WH-CONC', 'name' => 'Warehouse', 'kind' => 'warehouse']);
        $transit   = Location::create(['organization_id' => $org->id, 'code' => 'TR-CONC', 'name' => 'Transit', 'kind' => 'transit']);
        $product   = ProductTemplate::create(['codigo' => 'CONC-01', 'nome' => 'Implante Última Unidade', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);
        $lot       = DeviceLot::create(['product_template_id' => $product->id, 'lot_code' => 'LOT-CONC-1', 'expiry_date' => '2030-01-01']);

        $surgery = Surgery::factory()->create();
        $ledger = app(CustodyLedgerService::class);
        $ledger->recordReceipt($warehouse, [
            ['product_template_id' => $product->id, 'device_lot_id' => $lot->id, 'quantity' => 1],
        ], idempotencyKey: 'rcpt-conc-1');

        // 1) Corrida real pela última unidade com duas conexões independentes (chaves distintas)
        $buildWorker = function (string $idemKey) use ($user, $warehouse, $transit, $product, $lot, $surgery): string {
            return sprintf(
                'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); ' .
                'auth()->loginUsingId(%d); ' .
                '$svc = app(App\Modules\Traceability\Application\Services\CustodyLedgerService::class); ' .
                '$wh = App\Modules\Traceability\Domain\Models\Location::find(%d); ' .
                '$tr = App\Modules\Traceability\Domain\Models\Location::find(%d); ' .
                'try { $svc->transfer($wh, "available", $tr, "in_transit", [["product_template_id" => %d, "device_lot_id" => %d, "quantity" => 1]], "dispatch", %d, %s); echo "OK"; } ' .
                'catch (Throwable $e) { echo "ERR:" . $e->getMessage(); exit(1); }',
                $user->id,
                $warehouse->id,
                $transit->id,
                $product->id,
                $lot->id,
                $surgery->id,
                var_export($idemKey, true)
            );
        };

        $env = $this->childEnv();
        $p1 = new Process([PHP_BINARY, '-r', $buildWorker('race-key-1')], base_path(), $env);
        $p2 = new Process([PHP_BINARY, '-r', $buildWorker('race-key-2')], base_path(), $env);
        $p1->start();
        $p2->start();
        $p1->wait();
        $p2->wait();

        $okCount = (int) ($p1->isSuccessful() && trim($p1->getOutput()) === 'OK')
                 + (int) ($p2->isSuccessful() && trim($p2->getOutput()) === 'OK');

        $this->assertSame(1, $okCount, sprintf(
            'Exatamente uma expedição concorrente deve vencer. P1=[%s] P2=[%s]',
            trim($p1->getOutput() . ' ' . $p1->getErrorOutput()),
            trim($p2->getOutput() . ' ' . $p2->getErrorOutput())
        ));

        $whKey = BalanceProjection::makeBucketKey($tenant->id, $product->id, $lot->id, null, $warehouse->id, 'available');
        $trKey = BalanceProjection::makeBucketKey($tenant->id, $product->id, $lot->id, null, $transit->id, 'in_transit', $surgery->id);

        $this->assertSame('0.0000', BalanceProjection::where('bucket_key', $whKey)->value('quantity'));
        $this->assertSame('1.0000', BalanceProjection::where('bucket_key', $trKey)->value('quantity'));

        // 2) Idempotência sob requisições concorrentes (mesma Idempotency-Key simultânea)
        $receiptWorker = sprintf(
            'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); ' .
            'auth()->loginUsingId(%d); ' .
            '$svc = app(App\Modules\Traceability\Application\Services\CustodyLedgerService::class); ' .
            '$wh = App\Modules\Traceability\Domain\Models\Location::find(%d); ' .
            'try { $ev = $svc->recordReceipt($wh, [["product_template_id" => %d, "device_lot_id" => %d, "quantity" => 5]], "concurrent-idem-key"); echo "EV:" . $ev->id; } ' .
            'catch (Throwable $e) { echo "ERR:" . get_class($e) . ":" . $e->getMessage(); exit(1); }',
            $user->id,
            $warehouse->id,
            $product->id,
            $lot->id
        );

        $r1 = new Process([PHP_BINARY, '-r', $receiptWorker], base_path(), $env);
        $r2 = new Process([PHP_BINARY, '-r', $receiptWorker], base_path(), $env);
        $r1->start();
        $r2->start();
        $r1->wait();
        $r2->wait();

        // No máximo 1 entrada de 5 deve ter sido aplicada (a outra ou retorna o mesmo EV ou bate no unique constraint de idempotência)
        $this->assertSame('5.0000', BalanceProjection::where('bucket_key', $whKey)->value('quantity'));
        $this->assertSame(3, CustodyEvent::count()); // 1 receipt inicial + 1 dispatch vencedor + 1 receipt idempotente

        // 3) Reconstrução consistente após concorrência
        $check = $ledger->reconstructBalances($tenant->id);
        $this->assertTrue($check['consistent']);
        $this->assertEmpty($check['diffs']);

        // Limpa o banco descartável ao final para não poluir testes subsequentes com RefreshDatabase
        Artisan::call('migrate:fresh', ['--force' => true]);
    }
}
