<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\BalanceProjection;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\SerializedUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Entrada de estoque pela tela: grava no ledger e, até a etapa 6B, também no StockItem. */
class StockReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private ProductTemplate $screw;
    private ProductTemplate $plate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => 'admin']);
        $this->actingAs($this->admin);
        $this->screw = $this->product('GF-PARAF');
        $this->plate = $this->product('GF-PLACA', ['requer_numero_serie' => 1]);
    }

    private function product(string $code, array $extra = []): ProductTemplate
    {
        $this->post(route('stock.products.store'), $extra + [
            'codigo' => $code, 'nome' => "Produto {$code}", 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma', 'requer_lote' => 1,
        ])->assertSessionHasNoErrors();

        return ProductTemplate::where('codigo', $code)->sole();
    }

    private function enter(ProductTemplate $product, array $data)
    {
        return $this->post(route('stock.items.store', $product), $data + ['quantidade' => 1, 'idempotency_key' => (string) Str::uuid()]);
    }

    private function available(ProductTemplate $product): float
    {
        return (float) BalanceProjection::where('product_template_id', $product->id)->where('custody_state', 'available')->sum('quantity');
    }

    private function assertLedgerConsistent(): void
    {
        $this->assertTrue(app(CustodyLedgerService::class)->reconstructBalances($this->admin->tenant_id)['consistent']);
    }

    public function test_golden_flow_steps_1_and_2(): void
    {
        $this->enter($this->screw, ['lote' => 'L-100', 'validade' => '2030-01-01', 'quantidade' => 20])
            ->assertRedirect(route('stock.index'))->assertSessionHas('success');
        $this->enter($this->plate, ['lote' => 'P-100', 'numero_serie' => 'SN-100', 'validade' => '2030-01-01'])->assertSessionHas('success');

        $this->assertSame([20.0, 1.0], [$this->available($this->screw), $this->available($this->plate)]);
        $this->assertSame([20, 1], StockItem::orderBy('id')->pluck('quantidade')->all());
        $this->assertSame('2030-01-01', DeviceLot::where('lot_code', 'L-100')->sole()->expiry_date->toDateString());
        $this->assertSame('SN-100', SerializedUnit::sole()->serial_number);

        $this->actingAs(User::factory()->create(['tenant_id' => $this->admin->tenant_id, 'role' => 'auditor']))
            ->get(route('traceability.explorer', ['lot_code' => 'L-100', 'q' => 'L-100']))
            ->assertOk()->assertSee('L-100')->assertSee('GF-PARAF');
        $this->assertLedgerConsistent();
    }

    public function test_entry_rules(): void
    {
        $this->enter($this->plate, ['numero_serie' => 'SN-1'])->assertSessionHasErrors('lote');
        $this->enter($this->plate, ['lote' => 'P-1', 'numero_serie' => 'SN-1', 'quantidade' => 2])->assertSessionHasErrors('quantidade');
        $this->enter($this->screw, ['lote' => 'L-1', 'numero_serie' => 'SN-1', 'quantidade' => 2])->assertSessionHasErrors('quantidade');

        // Série em produto que não exige lote continua precisando do lote.
        $free = $this->product('GF-LIVRE', ['requer_lote' => 0]);
        $this->enter($free, ['numero_serie' => 'SN-1'])->assertSessionHasErrors('lote');
        $this->enter($free, ['validade' => '2030-01-01'])->assertSessionHasErrors('lote');
        $this->assertSame(0, CustodyEvent::count() + StockItem::count() + DeviceLot::count() + SerializedUnit::count());

        $this->enter($free, ['quantidade' => 3])->assertSessionHasNoErrors();
        $this->assertSame(3.0, $this->available($free));
        $this->assertLedgerConsistent();
    }

    public function test_same_lot_with_another_expiry_is_refused_without_partial_record(): void
    {
        $this->enter($this->screw, ['lote' => 'L-1', 'validade' => '2030-01-01', 'quantidade' => 5]);
        $this->enter($this->screw, ['lote' => 'L-1', 'validade' => '2031-01-01', 'quantidade' => 5])->assertSessionHasErrors('validade');
        $this->assertSame([5.0, 1, 1], [$this->available($this->screw), StockItem::count(), CustodyEvent::count()]);

        // Sem informar a validade, vale a que o lote já tem.
        $this->enter($this->screw, ['lote' => 'L-1', 'quantidade' => 2])->assertSessionHasNoErrors();
        $this->assertSame([7.0, 1], [$this->available($this->screw), DeviceLot::count()]);
        $this->assertSame('2030-01-01', StockItem::latest('id')->first()->validade->toDateString());
        $this->assertLedgerConsistent();
    }

    public function test_missing_expiry_stays_empty_and_is_shown_as_not_informed(): void
    {
        $this->enter($this->screw, ['lote' => 'L-SEM', 'quantidade' => 4]);
        $this->assertNull(DeviceLot::sole()->expiry_date);

        $this->get(route('stock.index'))->assertOk()->assertSee('L-SEM')->assertSee('não informada');
        $this->get(route('stock.products.show', $this->screw))->assertOk()->assertSee('L-SEM')->assertSee('não informada');

        $this->enter($this->screw, ['lote' => 'L-SEM', 'validade' => '2030-01-01']);
        $this->assertSame('2030-01-01', DeviceLot::sole()->expiry_date->toDateString());
    }

    public function test_double_click_does_not_repeat_the_entry(): void
    {
        $html = $this->get(route('stock.items.create', $this->plate))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([^"]+)"/', $html, $match));
        $data = ['lote' => 'P-1', 'numero_serie' => 'SN-1', 'idempotency_key' => $match[1]];

        $this->enter($this->plate, $data)->assertSessionHas('success');
        $this->enter($this->plate, $data)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([1, 1, 1.0], [CustodyEvent::count(), StockItem::count(), $this->available($this->plate)]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'stock.received')->count());

        // Mesma chave com outro conteúdo: nada é gravado e o formulário volta com chave nova.
        $this->enter($this->plate, ['numero_serie' => 'SN-2'] + $data)
            ->assertRedirect(route('stock.items.create', $this->plate))->assertSessionHas('error');
        $this->get(route('stock.items.create', $this->plate))->assertSee('SN-2')->assertDontSee($match[1]);
        $this->assertSame(1, StockItem::count());
    }

    public function test_repeated_serial_is_refused_and_a_reversed_entry_can_be_redone(): void
    {
        $this->enter($this->plate, ['lote' => 'P-ERRADO', 'numero_serie' => 'SN-1']);
        $this->enter($this->plate, ['lote' => 'P-ERRADO', 'numero_serie' => 'SN-1'])->assertSessionHasErrors('numero_serie');
        $this->assertSame(1, CustodyEvent::count());

        app(CaseCustodyWorkflowService::class)->reverseEvent(CustodyEvent::sole(), 'Lote digitado errado');
        $this->assertSame(0.0, $this->available($this->plate));

        $this->enter($this->plate, ['lote' => 'P-CERTO', 'numero_serie' => 'SN-1'])->assertSessionHasNoErrors();
        $this->assertSame([1.0, 1, 1], [$this->available($this->plate), SerializedUnit::count(), StockItem::count()]);
        $this->assertSame('P-CERTO', SerializedUnit::sole()->lot->lot_code);
        $this->assertSame('P-CERTO', StockItem::sole()->lote);
        $this->assertLedgerConsistent();
    }

    public function test_roles_and_tenants(): void
    {
        $other = User::factory()->create(['tenant_id' => Tenant::create(['slug' => 'outro', 'name' => 'Outro'])->id, 'role' => 'admin']);
        $this->actingAs($other);
        $this->enter($this->screw, ['lote' => 'L-1'])->assertNotFound();

        $this->actingAs(User::factory()->create(['tenant_id' => $this->admin->tenant_id, 'role' => 'auditor']));
        $this->enter($this->screw, ['lote' => 'L-1'])->assertForbidden();
        $this->assertSame(0, CustodyEvent::withoutGlobalScope('tenant')->count());

        $this->actingAs($this->admin);
        $this->enter($this->screw, ['lote' => 'L-DO-A', 'quantidade' => 9]);
        $this->get(route('stock.index'))->assertSee('L-DO-A'); // consome a mensagem de sucesso, que cita o lote
        $this->actingAs($other)->get(route('stock.index'))->assertOk()->assertDontSee('L-DO-A')->assertDontSee('GF-PARAF');
    }

    public function test_screens_and_alerts_read_the_ledger(): void
    {
        $this->enter($this->screw, ['lote' => 'L-VENCIDO', 'validade' => now()->subDay()->toDateString(), 'quantidade' => 2]);
        $this->enter($this->screw, ['lote' => 'L-HOJE', 'validade' => now()->toDateString(), 'quantidade' => 3]);
        // Só no controle antigo: não é saldo.
        StockItem::create(['product_template_id' => $this->plate->id, 'lote' => 'L-ANTIGO', 'quantidade' => 7, 'status' => 'em_estoque']);

        $index = $this->get(route('stock.index'))->assertOk()
            ->assertSee('L-VENCIDO')->assertDontSee('L-ANTIGO')
            ->assertSeeInOrder(['Disponível', 'Em trânsito', 'Em caso', 'Inspeção', 'Quarentena']);
        $this->assertSame(['sem_estoque' => 1, 'near_expiry' => 1, 'vencidos' => 1], $index->viewData('alerts'));
        $this->get(route('dashboard'))->assertOk()->assertViewHas('kpis', fn (array $kpis) => $kpis['near_expiry'] === 1 && $kpis['expired'] === 1);

        $this->get(route('stock.products.show', $this->screw))->assertOk()
            ->assertSeeInOrder(['Disponível', 'Em trânsito', 'Em caso', 'Inspeção', 'Quarentena'])->assertSee('L-HOJE');
    }
}
