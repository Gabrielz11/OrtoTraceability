<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingOccurrence;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardMetricsAndCsvExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * AT-29: Dashboard separa FAIL de UNKNOWN com timestamp de cálculo e impacto por moeda;
     * exportação CSV neutraliza Formula Injection, isola por tenant, aplica RBAC e audita acesso.
     */
    public function test_at29_consolidated_metrics_safe_csv_export_and_tenant_isolation(): void
    {
        $tenantA = Tenant::ensureDefault();
        $tenantB = Tenant::create(['slug' => 'tenant-b-p13', 'name' => 'Tenant B P13', 'active' => true]);

        $auditorA        = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'auditor']);
        $instrumentatorA = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'instrumentator']);
        $adminB          = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']);

        // ── Tenant A: 1 FAIL (com Formula Injection no procedimento) + 1 UNKNOWN + saldo ──
        $this->actingAs($auditorA);

        $surgeryA = Surgery::factory()->create([
            'tenant_id'    => $tenantA->id,
            'procedimento' => "=CMD|'/C calc'!A0",
            'hospital'     => '+Hospital Teste A',
        ]);

        $runA = AuditRun::create([
            'tenant_id'           => $tenantA->id,
            'surgery_id'          => $surgeryA->id,
            'trigger'             => 'on_demand',
            'reference_time'      => now()->utc(),
            'rule_set_version'    => '1.0.0',
            'input_snapshot'      => ['demo' => true],
            'input_snapshot_hash' => hash('sha256', 'snap-a'),
            'status'              => 'completed',
            'overall_outcome'     => 'FAIL',
            'completed_at'        => now()->utc(),
        ]);

        $findingFailA = Finding::create([
            'tenant_id'      => $tenantA->id,
            'surgery_id'     => $surgeryA->id,
            'rule_key'       => 'AUD-003',
            'subject_key'    => 'product:SCREW',
            'stable_key'     => "t:{$tenantA->id}|c:{$surgeryA->id}|r:AUD-003|s:product:SCREW",
            'current_status' => 'open',
            'last_outcome'   => 'FAIL',
            'severity'       => 'high',
            'last_run_id'    => $runA->id,
        ]);

        FindingOccurrence::create([
            'tenant_id'         => $tenantA->id,
            'audit_run_id'      => $runA->id,
            'finding_id'        => $findingFailA->id,
            'rule_key'          => 'AUD-003',
            'rule_version'      => '1.0.0',
            'subject_key'       => 'product:SCREW',
            'outcome'           => 'FAIL',
            'severity'          => 'high',
            'potential_amount'  => '600.0000',
            'currency'          => 'BRL',
            'explanation'       => '@SUM(1+1) divergência de cobrança',
            'input_fingerprint' => hash('sha256', 'fp-fail-a'),
        ]);

        $findingUnknownA = Finding::create([
            'tenant_id'      => $tenantA->id,
            'surgery_id'     => $surgeryA->id,
            'rule_key'       => 'AUD-002',
            'subject_key'    => 'case',
            'stable_key'     => "t:{$tenantA->id}|c:{$surgeryA->id}|r:AUD-002|s:case",
            'current_status' => 'open',
            'last_outcome'   => 'UNKNOWN',
            'severity'       => 'warning',
            'last_run_id'    => $runA->id,
        ]);

        FindingOccurrence::create([
            'tenant_id'         => $tenantA->id,
            'audit_run_id'      => $runA->id,
            'finding_id'        => $findingUnknownA->id,
            'rule_key'          => 'AUD-002',
            'rule_version'      => '1.0.0',
            'subject_key'       => 'case',
            'outcome'           => 'UNKNOWN',
            'severity'          => 'warning',
            'explanation'       => 'Autorização ausente.',
            'input_fingerprint' => hash('sha256', 'fp-unk-a'),
        ]);

        // Saldo no Tenant A
        $distA = Organization::create(['code' => 'P13-DA', 'name' => 'Dist A', 'kind' => 'distributor']);
        $whA   = Location::create(['organization_id' => $distA->id, 'code' => 'WH-P13-A', 'name' => 'WH A', 'kind' => 'warehouse']);
        $prodA = ProductTemplate::create([
            'codigo'     => 'P13-A',
            'nome'       => '=Produto Formula A',
            'fabricante' => 'DemoMed',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);
        $lotA = DeviceLot::create(['product_template_id' => $prodA->id, 'lot_code' => 'L-P13-A', 'expiry_date' => '2030-01-01']);
        app(CustodyLedgerService::class)->recordReceipt($whA, [[
            'product_template_id' => $prodA->id,
            'device_lot_id'       => $lotA->id,
            'quantity'            => 5,
        ]], idempotencyKey: 'p13-rcpt-a');

        // ── Tenant B: achado confidencial que NÃO pode vazar ──
        $this->actingAs($adminB);
        $surgeryB = Surgery::factory()->create([
            'tenant_id'    => $tenantB->id,
            'procedimento' => 'Cirurgia Secreta Tenant B',
            'hospital'     => 'Hospital Confidencial B',
        ]);
        Finding::create([
            'tenant_id'      => $tenantB->id,
            'surgery_id'     => $surgeryB->id,
            'rule_key'       => 'AUD-003',
            'subject_key'    => 'product:SECRET',
            'stable_key'     => "t:{$tenantB->id}|c:{$surgeryB->id}|r:AUD-003|s:product:SECRET",
            'current_status' => 'open',
            'last_outcome'   => 'FAIL',
            'severity'       => 'critical',
        ]);

        // 1. RBAC: instrumentador não pode exportar CSV (403)
        $this->actingAs($instrumentatorA)
            ->get(route('reports.export.findings'))
            ->assertForbidden();

        // 2. API métricas consolidadas separa FAIL de UNKNOWN com timestamp e moeda
        Sanctum::actingAs($auditorA);
        $metricsResp = $this->getJson('/api/dashboard/audit-metrics?period=30d')
            ->assertOk()
            ->assertJsonPath('period', '30d')
            ->assertJsonPath('open_fail', 1)
            ->assertJsonPath('open_unknown', 1)
            ->assertJsonPath('potential_amount_by_currency.BRL', '600.0000');

        $this->assertNotEmpty($metricsResp->json('calculated_at'));

        // 3. Exportação CSV de achados neutraliza Formula Injection e isola tenant
        $findingsResp = $this->actingAs($auditorA)
            ->get(route('reports.export.findings'))
            ->assertOk();

        $csvFindings = $findingsResp->streamedContent();
        $this->assertStringContainsString("'=CMD|'/C calc'!A0", $csvFindings);
        $this->assertStringContainsString("'+Hospital Teste A", $csvFindings);
        $this->assertStringContainsString("'@SUM(1+1) divergência de cobrança", $csvFindings);
        $this->assertStringNotContainsString('Hospital Confidencial B', $csvFindings);
        $this->assertStringNotContainsString('product:SECRET', $csvFindings);

        // 4. Exportação CSV de saldos neutraliza Formula Injection e registra auditoria
        $balancesResp = $this->actingAs($auditorA)
            ->get(route('reports.export.balances'))
            ->assertOk();

        $csvBalances = $balancesResp->streamedContent();
        $this->assertStringContainsString("'=Produto Formula A", $csvBalances);
        $this->assertStringContainsString('L-P13-A', $csvBalances);

        $this->assertSame(
            2,
            SecurityAuditEvent::where('stream', 'report_export')->where('action', 'report.exported')->count()
        );
    }

    /**
     * Valida alternância de idioma PT_BR <-> EN no layout e dashboard sem afetar padrão pt_BR.
     */
    public function test_locale_switcher_toggles_dashboard_between_portuguese_and_english(): void
    {
        $tenant = Tenant::ensureDefault();
        $admin  = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);

        // Padrão pt_BR
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Resumo de Auditoria Determinística')
            ->assertSee('Dados Incompletos (UNKNOWN)');

        // Troca para inglês
        $this->actingAs($admin)
            ->post(route('preferences.locale'), ['locale' => 'en'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Deterministic Audit Summary')
            ->assertSee('Incomplete Data (UNKNOWN)')
            ->assertSee('Export Findings CSV');

        // Idioma inválido faz fallback seguro para pt_BR
        $this->actingAs($admin)
            ->post(route('preferences.locale'), ['locale' => 'xx_INVALID'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Resumo de Auditoria Determinística');
    }
}
