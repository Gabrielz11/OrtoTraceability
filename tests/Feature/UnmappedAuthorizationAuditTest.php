<?php

namespace Tests\Feature;

use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingOccurrence;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/** AUD-002 com linhas da guia que não apontam para um produto do catálogo (regras 1.1.0). */
class UnmappedAuthorizationAuditTest extends TestCase
{
    use BuildsCustodyScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
        $this->stock(50);
    }

    /** Linhas: 'id' com produto, 'free' sem código, ou o próprio código, sem produto. */
    public static function scenarios(): array
    {
        return [
            'sem linha não mapeada, dentro'             => [[['id', 5]], 5, 'PASS'],
            'sem linha não mapeada, acima'              => [[['id', 3]], 5, 'FAIL'],
            'dentro do autorizado'                      => [[['id', 3], ['free', 2]], 3, 'PASS'],
            'excesso igual à soma não mapeada'          => [[['id', 3], ['free', 1], ['free', 1]], 5, 'UNKNOWN'],
            'excesso maior que a soma'                  => [[['id', 3], ['free', 1]], 5, 'FAIL'],
            'linha não mapeada em outra unidade'        => [[['id', 3], ['free', 1, ['uom' => 'CX']]], 5, 'UNKNOWN'],
            'soma insuficiente e outra unidade'         => [[['id', 3], ['free', 1], ['free', 1, ['uom' => 'CX']]], 5, 'UNKNOWN'],
            'consumo em outra unidade'                  => [[['id', 3], ['free', 1]], 5, 'UNKNOWN', 'CX'],
            'fora da guia, cabe na soma'                => [[['free', 5]], 3, 'UNKNOWN'],
            'fora da guia, passa da soma'               => [[['free', 2]], 3, 'FAIL'],
            'não mapeada sem cobertura não soma'        => [[['id', 3], ['free', 5, ['coberto' => false]]], 5, 'FAIL'],
            'produto sem cobertura conta zero'          => [[['id', 5, ['coberto' => false]], ['free', 2]], 3, 'FAIL'],
            'negado não usa a linha livre'              => [[['id', 5, ['coberto' => false]], ['free', 2]], 2, 'FAIL'],
            'negado, linha livre em outra unidade'      => [[['id', 5, ['coberto' => false]], ['free', 2, ['uom' => 'CX']]], 2, 'FAIL'],
            'negado identificado só pelo código'        => [[[' sc-screw', 5, ['coberto' => false]], ['free', 2]], 2, 'FAIL'],
            'negado em parte, acima do coberto'         => [[['id', 3], ['id', 2, ['coberto' => false]], ['free', 2]], 5, 'FAIL'],
            'negado em parte, dentro do coberto'        => [[['id', 3], ['id', 2, ['coberto' => false]], ['free', 2]], 3, 'PASS'],
            'produto e código somam, dentro'            => [[['id', 3], ['SC-SCREW', 2]], 5, 'PASS'],
            'produto e código somam, acima'             => [[['id', 3], ['SC-SCREW', 2]], 6, 'FAIL'],
            'código com caixa e espaços diferentes'     => [[['id', 3], ['  sc-Screw ', 2]], 5, 'PASS'],
            'código com acento não é o mesmo'           => [[['SC-SCRÉW', 5]], 3, 'UNKNOWN'],
            'código só de outro tenant'                 => [[['B-ONLY', 5]], 3, 'UNKNOWN'],
            'produto com código antigo na linha'        => [[['id', 5, ['codigo_produto' => 'CODIGO-ANTIGO']]], 5, 'PASS'],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_consumption_against_mapped_and_unmapped_lines(array $lines, int $used, string $expected, string $uom = 'EA'): void
    {
        $tenantB = Tenant::create(['slug' => 'tenant-b-aud', 'name' => 'Tenant B', 'active' => true]);
        ProductTemplate::withoutEvents(fn () => ProductTemplate::forceCreate([
            'tenant_id' => $tenantB->id, 'codigo' => 'B-ONLY', 'nome' => 'Produto B', 'fabricante' => 'DemoMed', 'tipo' => 'consumivel', 'categoria' => 'trauma',
        ]));
        $guide = $this->authorizeLines($lines);
        $this->consume($used, $uom);

        $run = $this->audit();
        $occurrence = $this->aud002($run, 'product:SC-SCREW');

        $this->assertSame($expected, $occurrence->outcome);
        // Nenhuma linha sem produto vira sujeito, nem pelo código nem pela descrição.
        $this->assertSame(['product:SC-SCREW'], $run->occurrences->where('rule_key', 'AUD-002')->pluck('subject_key')->values()->all());

        if ($expected === 'UNKNOWN') {
            $unmapped = $guide->items->where('coberto', true)->whereNull('product_template_id');
            $this->assertSame($unmapped->map(fn ($i) => "authorization_item:{$i->id}")->values()->all(), $occurrence->missing_inputs);
            $this->assertStringContainsString('sem produto identificado', $occurrence->explanation);
            $this->assertStringContainsString('Identifique o produto', $occurrence->explanation);
        } else {
            $this->assertSame([], $occurrence->missing_inputs);
        }
    }

    public function test_explanation_says_the_authorization_denied_the_product(): void
    {
        $this->authorizeLines([['id', 5, ['coberto' => false]], ['free', 2]]);
        $this->consume(2);

        $occurrence = $this->aud002($this->audit(), 'product:SC-SCREW');

        $this->assertStringContainsString('A guia negou cobertura para este produto', $occurrence->explanation);
        $this->assertStringContainsString('sem cobertura confirmada', $occurrence->explanation);
        $this->assertStringNotContainsString('irregular', $occurrence->explanation);
    }

    public function test_snapshot_records_whether_each_line_is_mapped(): void
    {
        $this->authorizeLines([['id', 1], [' sc-screw', 1], ['free', 1]]);

        $lines = $this->audit()->fresh()->input_snapshot['authorization']['lines'];

        $this->assertSame([true, true, false], array_column($lines, 'mapped'));
        $this->assertSame(['SC-SCREW', 'SC-SCREW', null], array_column($lines, 'catalog_code'));
    }

    public function test_unmapped_line_without_consumption_creates_no_product_subject(): void
    {
        $this->authorizeLines([['free', 2]]);

        $occurrence = $this->audit()->occurrences->where('rule_key', 'AUD-002')->sole();

        $this->assertSame(['case', 'PASS'], [$occurrence->subject_key, $occurrence->outcome]);
    }

    public function test_each_excess_is_compared_alone_with_the_unmapped_total(): void
    {
        $other = ProductTemplate::create(['codigo' => 'SC-PLATE', 'nome' => 'Placa Demo', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma']);
        $lot = DeviceLot::create(['product_template_id' => $other->id, 'lot_code' => 'SC-L2', 'expiry_date' => '2030-01-01']);
        $plates = [['product_template_id' => $other->id, 'device_lot_id' => $lot->id, 'quantity' => 2]];
        $this->ledger->recordReceipt($this->warehouse, $plates);

        $this->authorizeLines([['free', 2]]);
        $this->consume(2);
        $this->sendToCase($this->surgery, $plates);
        $this->workflow->recordConsumption($this->surgery, $this->hospital, $plates);

        $run = $this->audit();

        $this->assertSame('UNKNOWN', $this->aud002($run, 'product:SC-SCREW')->outcome);
        $this->assertSame('UNKNOWN', $this->aud002($run, 'product:SC-PLATE')->outcome);
    }

    public function test_reaudit_moves_the_same_finding_and_keeps_old_runs(): void
    {
        $guide = $this->authorizeLines([['id', 3]]);
        $this->consume(5);
        $first = $this->audit();
        $finding = Finding::where('rule_key', 'AUD-002')->sole();
        $this->assertSame('FAIL', $finding->last_outcome);

        // Regra que não conclui deixa o produto como estava.
        $this->travel(1)->minutes();
        $this->audit(['consumption_complete' => false]);
        $this->assertSame('FAIL', $finding->fresh()->last_outcome);

        $this->travel(1)->minutes();
        app(AuthorizationService::class)->createRevision($guide, [], [
            ['product_template_id' => $this->product->id, 'quantidade_autorizada' => 3],
            ['descricao_produto' => 'Item sem cadastro', 'quantidade_autorizada' => 2],
        ], 'Complemento');
        $second = $this->audit();

        $this->assertSame('UNKNOWN', $finding->fresh()->last_outcome);
        $this->assertSame($finding->id, $this->aud002($second, 'product:SC-SCREW')->finding_id);
        $this->assertSame('1.1.0', $second->rule_set_version);
        $this->assertSame('FAIL', $this->aud002($first->fresh(), 'product:SC-SCREW')->outcome);
    }

    /** O mapeamento é deduzido do catálogo, não é fato: só afeta a AUD-002. */
    public function test_mapping_change_does_not_reopen_exceptions_of_other_rules(): void
    {
        $this->authorizeLines([['SC-NOVO', 5]]);
        $this->consume(3);
        $this->audit();
        $evidence = Finding::where('rule_key', 'AUD-007')->sole();
        $aud002 = Finding::where('rule_key', 'AUD-002')->sole();
        $evidence->update(['current_status' => 'accepted_exception']);
        $aud002->update(['current_status' => 'accepted_exception']);

        ProductTemplate::create(['codigo' => 'sc-novo', 'nome' => 'Novo', 'fabricante' => 'DemoMed', 'tipo' => 'consumivel', 'categoria' => 'trauma']);
        $this->travel(1)->minutes();
        $this->audit();

        $this->assertSame('accepted_exception', $evidence->fresh()->current_status);
        $this->assertSame(['open', 'FAIL'], [$aud002->fresh()->current_status, $aud002->fresh()->last_outcome]);
    }

    /** Guia como as gravadas antes da recusa de código do catálogo sem produto. */
    private function authorizeLines(array $lines): Authorization
    {
        $service = app(AuthorizationService::class);
        $draft = $service->store($this->surgery, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida']);

        foreach ($lines as $line) {
            [$kind, $quantity, $extra] = $line + [2 => []];
            AuthorizationItem::create($extra + [
                'authorization_id'      => $draft->id,
                'product_template_id'   => $kind === 'id' ? $this->product->id : null,
                'codigo_produto'        => match ($kind) { 'id' => 'SC-SCREW', 'free' => null, default => $kind },
                'descricao_produto'     => 'Descrição livre',
                'quantidade_autorizada' => $quantity,
                'uom'                   => 'EA',
                'coberto'               => true,
            ]);
        }

        return $service->confirm($draft, 'complete');
    }

    private function consume(int $quantity, string $uom = 'EA'): void
    {
        $lines = $this->lines($quantity, ['uom' => $uom]);
        $this->sendToCase($this->surgery, $lines);
        $this->workflow->recordConsumption($this->surgery, $this->hospital, $lines);
    }

    private function audit(array $policy = []): AuditRun
    {
        return app(DeterministicAuditEngineService::class)->runForSurgery($this->surgery, now(), 'on_demand', $policy);
    }

    private function aud002(AuditRun $run, string $subject): FindingOccurrence
    {
        return $run->occurrences->where('rule_key', 'AUD-002')->where('subject_key', $subject)->sole();
    }
}
