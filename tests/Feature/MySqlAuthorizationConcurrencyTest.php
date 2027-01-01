<?php

namespace Tests\Feature;

use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\Concerns\RunsConcurrentProcesses;
use Tests\TestCase;

/** Locks da guia com concorrência real. Sem RefreshDatabase: os filhos precisam ver os commits. */
class MySqlAuthorizationConcurrencyTest extends TestCase
{
    use BuildsCustodyScenario, RunsConcurrentProcesses;

    private bool $prepared = false;
    private AuthorizationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDedicatedMysql();
        $this->prepared = true;
        $this->buildCustodyScenario();
        $this->service = app(AuthorizationService::class);
        @unlink($this->barrier());
    }

    protected function tearDown(): void
    {
        @unlink($this->barrier());
        if ($this->prepared) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Artisan::call('migrate:fresh', ['--force' => true]);
        }

        parent::tearDown();
    }

    private function draft(): Authorization
    {
        return $this->service->store($this->surgery, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'], [
            ['descricao_produto' => 'Parafuso Demo', 'quantidade_autorizada' => 1],
        ]);
    }

    /** Trecho do filho: avisa que já leu o que precisava e espera a liberação do pai. */
    private function readyAndWait(): string
    {
        return sprintf('echo "READY "; while (!file_exists(%s)) { usleep(1000); }', var_export($this->barrier(), true));
    }

    private function barrier(): string
    {
        return storage_path('framework/testing/authorization-barrier');
    }

    /** Filho que carrega a guia (ainda rascunho) e só depois da liberação executa a chamada. */
    private function onAuthorization(Authorization $authorization, string $call): Process
    {
        return $this->child($this->user->id, sprintf(
            '$service = app(%s::class); $guia = %s::find(%d); %s %s echo "OK";',
            AuthorizationService::class, Authorization::class, $authorization->id, $this->readyAndWait(), $call
        ));
    }

    /** Segura a cirurgia até os filhos estarem parados nela; depois libera e espera todos. */
    private function releaseTogether(Process ...$processes): void
    {
        DB::beginTransaction();
        Surgery::whereKey($this->surgery->id)->lockForUpdate()->first();
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->awaitReady($process);
        }
        touch($this->barrier());
        sleep(1);
        DB::commit();
        foreach ($processes as $process) {
            $process->wait();
        }
    }

    public function test_two_confirmations_leave_a_single_current_authorization(): void
    {
        $older = $this->draft();
        $newer = $this->draft();
        $confirm = '$service->confirm($guia, "complete", null, "Motivo");';
        $processes = [$this->onAuthorization($older, $confirm), $this->onAuthorization($newer, $confirm)];

        $this->releaseTogether(...$processes);

        // Em qualquer ordem a mais nova fica vigente: ou substitui a antiga, ou faz a antiga ser recusada.
        $details = $this->describe($processes[0]) . ' | ' . $this->describe($processes[1]);
        $this->assertSame([$newer->id], Authorization::where('document_state', 'confirmed')->pluck('id')->all(), $details);
        $this->assertSame('READY OK', $processes[1]->getOutput(), $details);
    }

    public function test_the_same_draft_is_confirmed_only_once(): void
    {
        $draft = $this->draft();
        $confirm = '$service->confirm($guia, "complete");';
        $processes = [$this->onAuthorization($draft, $confirm), $this->onAuthorization($draft, $confirm)];

        $this->releaseTogether(...$processes);

        $outputs = array_map(fn (Process $process) => $process->getOutput(), $processes);
        sort($outputs);
        $this->assertStringStartsWith('READY ERR:DomainException', $outputs[0]);
        $this->assertSame('READY OK', $outputs[1]);
    }

    public function test_two_stores_receive_different_revisions(): void
    {
        $body = sprintf(
            '$surgery = %s::find(%d); %s app(%s::class)->store($surgery, ["plano_saude" => "Operadora Demo"]); echo "OK";',
            Surgery::class, $this->surgery->id, $this->readyAndWait(), AuthorizationService::class
        );
        $processes = [$this->child($this->user->id, $body), $this->child($this->user->id, $body)];

        $this->releaseTogether(...$processes);

        $details = $this->describe($processes[0]) . ' | ' . $this->describe($processes[1]);
        $this->assertSame([1, 2], Authorization::orderBy('revision')->pluck('revision')->all(), $details);
    }

    public function test_item_added_during_the_confirmation_is_refused(): void
    {
        $draft = $this->draft();
        $adding = $this->onAuthorization($draft, '$service->addItem($guia, ["descricao_produto" => "Tardio", "quantidade_autorizada" => 1]);');

        DB::beginTransaction();
        $this->service->confirm($draft, 'complete');
        $adding->start();
        $this->awaitReady($adding);
        touch($this->barrier());
        sleep(1);
        $this->assertTrue($adding->isRunning(), $this->describe($adding));
        DB::commit();
        $adding->wait();

        $this->assertStringStartsWith('READY ERR:DomainException', $adding->getOutput(), $this->describe($adding));
        $this->assertSame(0, AuthorizationItem::where('descricao_produto', 'Tardio')->count());
    }

    public function test_the_same_invoice_sent_twice_creates_one_revision(): void
    {
        $body = sprintf(
            '$surgery = %s::find(%d); %s app(%s::class)->recordRevision($surgery, "FAT-PAR-1", [["product_ref" => "X", "quantity" => "1", "currency" => "BRL"]]); echo "OK";',
            Surgery::class, $this->surgery->id, $this->readyAndWait(), BillingObservationService::class
        );
        $processes = [$this->child($this->user->id, $body), $this->child($this->user->id, $body)];

        $this->releaseTogether(...$processes);

        $details = $this->describe($processes[0]) . ' | ' . $this->describe($processes[1]);
        $this->assertSame(['READY OK', 'READY OK'], array_map(fn (Process $p) => $p->getOutput(), $processes), $details);
        $this->assertSame([1], BillingObservation::pluck('revision')->all(), $details);
    }

    /** O tenant vem antes da cirurgia: quem espera por ele não pode já estar segurando a cirurgia. */
    public function test_waiting_for_the_tenant_does_not_hold_the_surgery(): void
    {
        $confirming = $this->onAuthorization($this->draft(), '$service->confirm($guia, "complete");');

        DB::beginTransaction();
        Tenant::whereKey($this->tenant->id)->lockForUpdate()->first();
        $confirming->start();
        $this->awaitReady($confirming);
        touch($this->barrier());
        sleep(1);
        $this->assertTrue($confirming->isRunning(), $this->describe($confirming));
        Surgery::whereKey($this->surgery->id)->lock('for update nowait')->first();
        DB::commit();
        $confirming->wait();

        $this->assertSame('READY OK', $confirming->getOutput(), $this->describe($confirming));
    }
}
