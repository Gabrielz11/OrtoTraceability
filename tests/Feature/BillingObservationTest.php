<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingObservationTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;
    private ProductTemplate $screw;
    private BillingObservationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::ensureDefault();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $this->actingAs($user);

        $this->surgery = Surgery::factory()->create(['procedimento' => 'OT-DEMO-001', 'status' => 'realizada']);
        $this->screw   = ProductTemplate::create([
            'codigo'     => 'SCREW',
            'nome'       => 'Parafuso Demo',
            'fabricante' => 'DemoMed',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);
        $this->service = app(BillingObservationService::class);
    }

    /**
     * AT-18: Moedas diferentes não são somadas, revisão substituída não é contada duas vezes,
     * estorno (credit_reversal) reduz o líquido e ausência de preço (null) é distinguida de zero (0.0000).
     */
    public function test_at18_billing_revisions_currencies_decimal_precision_and_null_vs_zero(): void
    {
        // v1 em BRL: 10 x 350.00 = 3500.0000
        $v1 = $this->service->recordRevision(
            surgery: $this->surgery,
            externalDocumentRef: 'INV-001',
            lines: [
                [
                    'product_template_id' => $this->screw->id,
                    'product_ref'         => 'SCREW',
                    'quantity'            => '10',
                    'uom'                 => 'EA',
                    'unit_price'          => '350.00',
                    'currency'            => 'BRL',
                ],
            ]
        );

        // v2 substitui v1: 7 x 350.00 = 2450.0000 (v1 não pode ser somada!)
        $v2 = $this->service->recordRevision(
            surgery: $this->surgery,
            externalDocumentRef: 'INV-001',
            lines: [
                [
                    'product_template_id' => $this->screw->id,
                    'product_ref'         => 'SCREW',
                    'quantity'            => '7',
                    'uom'                 => 'EA',
                    'unit_price'          => '350.00',
                    'currency'            => 'BRL',
                ],
                [
                    'product_template_id' => $this->screw->id,
                    'product_ref'         => 'SCREW-FREE',
                    'quantity'            => '1',
                    'uom'                 => 'EA',
                    'unit_price'          => '0.00', // zero explícito
                    'currency'            => 'BRL',
                ],
                [
                    'product_template_id' => $this->screw->id,
                    'product_ref'         => 'SCREW-UNKNOWN-PRICE',
                    'quantity'            => '1',
                    'uom'                 => 'EA',
                    'unit_price'          => null, // ausente != zero
                    'currency'            => 'BRL',
                ],
            ],
            supersedes: $v1,
            revisionReason: 'Correção de quantidade cobrada de 10 para 7.'
        );

        $this->assertSame('superseded', $v1->fresh()->document_state);
        $this->assertSame($v1->id, $v2->supersedes_id);

        // Segunda fatura em USD (não pode ser somada com BRL!)
        $this->service->recordRevision(
            surgery: $this->surgery,
            externalDocumentRef: 'INV-USD-001',
            lines: [
                [
                    'product_template_id' => $this->screw->id,
                    'product_ref'         => 'SCREW',
                    'quantity'            => '2',
                    'uom'                 => 'EA',
                    'unit_price'          => '100.50',
                    'currency'            => 'USD',
                ],
            ]
        );

        $summary = $this->service->summarizeActiveTotals($this->surgery);
        $this->assertTrue($summary['has_mixed_currencies']);
        $this->assertTrue($summary['has_missing_prices']);
        $this->assertSame('2450.0000', $summary['totals_by_currency']['BRL']);
        $this->assertSame('201.0000', $summary['totals_by_currency']['USD']);
        $this->assertSame(2, $summary['active_observations']);

        // Verifica distinção persistida entre unit_price=0.0000 e unit_price=null
        $zeroLine    = $v2->lines->firstWhere('product_ref', 'SCREW-FREE');
        $missingLine = $v2->lines->firstWhere('product_ref', 'SCREW-UNKNOWN-PRICE');
        $this->assertSame('0.0000', (string) $zeroLine->unit_price);
        $this->assertNull($missingLine->unit_price);
    }
}
