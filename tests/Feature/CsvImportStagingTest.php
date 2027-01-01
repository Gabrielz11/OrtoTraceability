<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Import\Application\Services\CsvImportService;
use App\Modules\Import\Application\Services\CsvSecurityValidator;
use App\Modules\Import\Domain\Models\ImportBatch;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CsvImportStagingTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $adminA;
    private User $instrumentatorA;
    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::ensureDefault();
        $this->tenantB = Tenant::create(['slug' => 'tenant-b-csv', 'name' => 'Tenant B CSV', 'active' => true]);

        $this->adminA          = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'admin']);
        $this->instrumentatorA = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'instrumentator']);
        $this->adminB          = User::factory()->create(['tenant_id' => $this->tenantB->id, 'role' => 'admin']);
    }

    /**
     * AT-27 & AT-28: Staging com prévia + rejeições por linha (incluindo Formula Injection)
     * e commit transacional idempotente sem duplicação em reenvio ou recommit.
     */
    public function test_at27_at28_csv_staging_preview_row_errors_and_idempotent_commit(): void
    {
        // RBAC: instrumentador não acessa importações
        $this->actingAs($this->instrumentatorA)
            ->get(route('imports.index'))
            ->assertForbidden();

        // CSV com:
        // - linha 2: produto válido
        // - linha 3: texto com payload SQLi literal (não deve alterar banco nem quebrar)
        // - linha 4: Formula Injection (=CMD|...) -> rejeitada
        // - linha 5: tipo enum inválido -> rejeitada
        $csv = implode("\n", [
            'codigo,nome,fabricante,tipo,categoria,requer_lote,requer_numero_serie',
            'IMP-001,Placa Bloqueada CSV,DemoMed,implante_esteril,trauma,1,0',
            "IMP-002,\"Parafuso'); DROP TABLE product_templates; --\",DemoMed,implante_esteril,trauma,1,0",
            'IMP-003,"=CMD|\'/C calc\'!A0",DemoMed,implante_esteril,trauma,1,0',
            'IMP-004,Produto Invalido,DemoMed,tipo_inexistente,trauma,1,0',
        ]);

        Sanctum::actingAs($this->adminA);

        // Spoofing de tenant_id: o arquivo inteiro é recusado e nada fica guardado.
        $this->post('/api/imports/stage', [
            'import_type' => 'products',
            'csv_file'    => UploadedFile::fake()->createWithContent('spoof.csv', "tenant_id,codigo,nome,fabricante,tipo,categoria\n999,IMP-001,Placa,DemoMed,implante_esteril,trauma"),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(0, ImportBatch::count());

        $file = UploadedFile::fake()->createWithContent('produtos.csv', $csv);
        $respStage = $this->post('/api/imports/stage', [
            'import_type'   => 'products',
            'source_system' => 'erp_csv',
            'csv_file'      => $file,
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $batchId = $respStage->json('batch.id');
        $this->assertSame('staged', $respStage->json('batch.status'));
        $this->assertSame(4, $respStage->json('batch.total_rows'));
        $this->assertSame(2, $respStage->json('batch.valid_rows'));
        $this->assertSame(2, $respStage->json('batch.rejected_rows'));

        // Antes do commit, nenhum produto foi gravado no catálogo
        $this->assertSame(0, ProductTemplate::whereIn('codigo', ['IMP-001', 'IMP-002', 'IMP-003', 'IMP-004'])->count());

        // Prévia Web acessível ao admin do Tenant A
        $this->actingAs($this->adminA)
            ->get(route('imports.show', $batchId))
            ->assertOk()
            ->assertSee('IMP-001')
            ->assertSee('Formula Injection');

        // Tenant B não pode ver nem commitar o lote do Tenant A
        Sanctum::actingAs($this->adminB);
        $this->getJson("/api/imports/{$batchId}")->assertStatus(404);
        $this->postJson("/api/imports/{$batchId}/commit")->assertStatus(404);

        // Commit transacional pelo Tenant A (AT-28)
        Sanctum::actingAs($this->adminA);
        $respCommit = $this->postJson("/api/imports/{$batchId}/commit")
            ->assertOk()
            ->assertJsonPath('batch.status', 'committed')
            ->assertJsonPath('batch.committed_rows', 2);

        // Apenas linhas válidas foram persistidas, sob tenantA, e tabela intacta após SQLi literal
        $p1 = ProductTemplate::where('codigo', 'IMP-001')->first();
        $p2 = ProductTemplate::where('codigo', 'IMP-002')->first();
        $this->assertNotNull($p1);
        $this->assertNotNull($p2);
        $this->assertSame($this->tenantA->id, (int) $p1->tenant_id);
        $this->assertNull(ProductTemplate::where('codigo', 'IMP-003')->first());
        $this->assertNull(ProductTemplate::where('codigo', 'IMP-004')->first());

        // Reexecutar commit (idempotência) e reenviar mesmo arquivo (file_sha256) NÃO duplica nada
        $this->postJson("/api/imports/{$batchId}/commit")
            ->assertOk()
            ->assertJsonPath('batch.committed_rows', 2);

        $fileAgain = UploadedFile::fake()->createWithContent('produtos_copia.csv', $csv);
        $respReplay = $this->post('/api/imports/stage', [
            'import_type' => 'products',
            'csv_file'    => $fileAgain,
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame($batchId, $respReplay->json('batch.id'));
        $this->assertSame(1, ImportBatch::count());
        $this->assertSame(2, ProductTemplate::whereIn('codigo', ['IMP-001', 'IMP-002'])->count());

        // Auditoria de segurança registrada
        $this->assertTrue(SecurityAuditEvent::where('stream', 'csv_import')->where('action', 'import.committed')->exists());
    }

    /**
     * AT-27/AT-28 para cobrança observada (billing_observations) + proteção contra uploads maliciosos.
     */
    public function test_billing_csv_import_and_malicious_file_rejection(): void
    {
        $this->actingAs($this->adminA);

        $product = ProductTemplate::create([
            'codigo'              => 'BILL-SCREW',
            'nome'                => 'Parafuso Cobrança CSV',
            'fabricante'          => 'DemoMed',
            'tipo'                => 'implante_esteril',
            'categoria'           => 'trauma',
            'requer_lote'         => true,
            'requer_numero_serie' => false,
        ]);

        $surgery = Surgery::factory()->create([
            'tenant_id' => $this->tenantA->id,
            'paciente'  => 'P-CSV-BILL',
        ]);

        $billingCsv = implode("\n", [
            'surgery_id;document_ref;business_line_key;product_code;quantity;unit_price;currency;line_type',
            "{$surgery->id};FAT-CSV-01;BL-1;BILL-SCREW;4;325.50;BRL;charge",
            "{$surgery->id};FAT-CSV-01;BL-BAD;NAO-EXISTE;-2;100.00;INVALID;charge",
        ]);

        $svc   = app(CsvImportService::class);
        $batch = $svc->stageCsv('billing_observations', $billingCsv, 'cobranca.csv', 'erp_billing', $this->adminA);

        $this->assertSame(1, $batch->valid_rows);
        $this->assertSame(1, $batch->rejected_rows);
        $this->assertSame(0, BillingObservation::count());

        $committed = $svc->commitBatch($batch, $this->adminA);
        $this->assertSame('committed', $committed->status);
        $this->assertSame(1, $committed->committed_rows);
        $this->assertSame(1, BillingObservation::count());

        // Segurança: bloqueia executável Windows (MZ), PHP webshell e bytes nulos
        $validator = app(CsvSecurityValidator::class);

        try {
            $validator->assertSafeFile("MZ\x90\x00\x03\x00binary_payload", 'fake.csv');
            $this->fail('Deveria rejeitar binário MZ.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('rejeitado', mb_strtolower($e->getMessage()));
        }

        try {
            $validator->assertSafeFile("<?php system(\$_GET['x']); ?>\ncodigo,nome", 'shell.csv');
            $this->fail('Deveria rejeitar webshell PHP.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('executável', mb_strtolower($e->getMessage()));
        }

        // Sanitização de exportação neutraliza fórmulas (reutilizável na P0-13)
        $this->assertSame("'=SUM(A1:A2)", CsvSecurityValidator::sanitizeForExport('=SUM(A1:A2)'));
        $this->assertSame("'+cmd|' /C calc'!A0", CsvSecurityValidator::sanitizeForExport("+cmd|' /C calc'!A0"));
        $this->assertSame('Placa 4.5mm', CsvSecurityValidator::sanitizeForExport('Placa 4.5mm'));
    }
}
