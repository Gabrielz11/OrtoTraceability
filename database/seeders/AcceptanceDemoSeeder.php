<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CaseCustodyWorkflowService;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use App\Modules\Traceability\Domain\Models\DeviceLot;
use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * Official synthetic acceptance demo seeder (P0-14, AT-30, Gate G3).
 * Fully idempotent: safe to re-run without duplicating records or touching unrelated dev data.
 * Synthetic data only — never uses real patients, hospitals, or credentials.
 */
class AcceptanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $previousUser = Auth::user();

        try {
            $this->seedTenantA();
            $this->seedTenantB();
        } finally {
            if ($previousUser) {
                Auth::setUser($previousUser);
            } else {
                Auth::logout();
            }
        }
    }

    private function seedTenantA(): void
    {
        $tenantA = Tenant::firstOrCreate(
            ['slug' => 'tenant-demo-a'],
            ['name' => 'Tenant Demo A (OPME)', 'active' => true]
        );

        $adminA = User::firstOrCreate(
            ['email' => 'demo.admin.a@ortotraceability.local'],
            [
                'tenant_id' => $tenantA->id,
                'name'      => 'Admin Demo A',
                'password'  => Hash::make('DemoPass#2026'),
                'role'      => 'admin',
            ]
        );

        User::firstOrCreate(
            ['email' => 'demo.auditor.a@ortotraceability.local'],
            [
                'tenant_id' => $tenantA->id,
                'name'      => 'Auditor Demo A',
                'password'  => Hash::make('DemoPass#2026'),
                'role'      => 'auditor',
            ]
        );

        User::firstOrCreate(
            ['email' => 'demo.instrumentator.a@ortotraceability.local'],
            [
                'tenant_id' => $tenantA->id,
                'name'      => 'Instrumentador Demo A',
                'password'  => Hash::make('DemoPass#2026'),
                'role'      => 'instrumentator',
            ]
        );

        Auth::setUser($adminA);

        $dist = Organization::firstOrCreate(
            ['code' => 'OT-DIST-A'],
            ['name' => 'Distribuidor Sintético A', 'kind' => 'distributor']
        );

        $hosp = Organization::firstOrCreate(
            ['code' => 'OT-HOSP-A'],
            ['name' => 'Hospital Sintético A', 'kind' => 'hospital']
        );

        $warehouse = Location::firstOrCreate(
            ['code' => 'OT-WH-A'],
            ['organization_id' => $dist->id, 'name' => 'Almoxarifado Central Demo A', 'kind' => 'warehouse']
        );
        $transit = Location::firstOrCreate(
            ['code' => 'OT-TR-A'],
            ['organization_id' => $dist->id, 'name' => 'Trânsito Demo A', 'kind' => 'transit']
        );
        $hospitalCase = Location::firstOrCreate(
            ['code' => 'OT-HC-A'],
            ['organization_id' => $hosp->id, 'name' => 'Centro Cirúrgico Demo A', 'kind' => 'hospital_case']
        );
        $returnInspection = Location::firstOrCreate(
            ['code' => 'OT-RI-A'],
            ['organization_id' => $dist->id, 'name' => 'Inspeção de Retorno Demo A', 'kind' => 'return_inspection']
        );

        $plate = ProductTemplate::firstOrCreate(
            ['codigo' => 'OT-PLATE'],
            [
                'nome'                => 'Placa Ortopédica Sintética OT',
                'fabricante'          => 'SyntheticMed',
                'tipo'                => 'implante_esteril',
                'categoria'           => 'trauma',
                'requer_lote'         => true,
                'requer_numero_serie' => false,
            ]
        );

        $screw = ProductTemplate::firstOrCreate(
            ['codigo' => 'OT-SCREW'],
            [
                'nome'                => 'Parafuso Ortopédico Sintético OT',
                'fabricante'          => 'SyntheticMed',
                'tipo'                => 'implante_esteril',
                'categoria'           => 'trauma',
                'requer_lote'         => true,
                'requer_numero_serie' => false,
            ]
        );

        $lotPlate = DeviceLot::firstOrCreate(
            ['product_template_id' => $plate->id, 'lot_code' => 'P001'],
            ['expiry_date' => '2030-01-01', 'status' => 'active']
        );

        $lotScrew = DeviceLot::firstOrCreate(
            ['product_template_id' => $screw->id, 'lot_code' => 'S001'],
            ['expiry_date' => '2030-01-01', 'status' => 'active']
        );

        $tEvent = Carbon::parse('2026-12-15 10:00:00', 'UTC');
        $tAudit = Carbon::parse('2026-12-15 12:00:00', 'UTC');

        $surgery = Surgery::firstOrCreate(
            ['paciente' => 'P-DEMO-001', 'procedimento' => 'OT-DEMO-001 Osteossíntese Sintética'],
            [
                'hospital'    => 'Hospital Sintético A',
                'medico'      => 'Dr. Exemplo Sintético',
                'plano_saude' => 'Convênio Demo A',
                'status'      => 'realizada',
                'data_hora'   => $tEvent,
            ]
        );

        // Idempotência: se o caso oficial já teve Run 1 executado, não repetir movimentações
        if (AuditRun::where('surgery_id', $surgery->id)->exists()) {
            return;
        }

        $ledger   = app(CustodyLedgerService::class);
        $workflow = app(CaseCustodyWorkflowService::class);
        $authSvc  = app(AuthorizationService::class);
        $billSvc  = app(BillingObservationService::class);
        $evSvc    = app(EvidenceService::class);
        $engine   = app(DeterministicAuditEngineService::class);

        // 1) Entrada no warehouse: 1 PLATE, 20 SCREW
        $ledger->recordReceipt($warehouse, [
            ['product_template_id' => $plate->id, 'device_lot_id' => $lotPlate->id, 'quantity' => 1],
            ['product_template_id' => $screw->id, 'device_lot_id' => $lotScrew->id, 'quantity' => 20],
        ], idempotencyKey: 'ot-demo-001-receipt', occurredAt: $tEvent->copy()->subDays(2));

        // 2) Autorização v1: 1 PLATE, 6 SCREW
        $authV1 = $authSvc->store($surgery, [
            'plano_saude'        => 'Convênio Demo A',
            'codigo_autorizacao' => 'OT-AUTH-V1',
            'status'             => 'recebida',
        ], [
            ['product_template_id' => $plate->id, 'codigo_produto' => 'OT-PLATE', 'descricao_produto' => 'Placa Sintética', 'quantidade_autorizada' => 1, 'coberto' => true],
            ['product_template_id' => $screw->id, 'codigo_produto' => 'OT-SCREW', 'descricao_produto' => 'Parafuso Sintético', 'quantidade_autorizada' => 6, 'coberto' => true],
        ]);
        $authSvc->confirm($authV1, 'complete', $tEvent->copy()->subDay());

        // 3) Expedição + Recebimento (1 PLATE, 10 SCREW)
        $workflow->dispatchToCase($surgery, $warehouse, $transit, [
            ['product_template_id' => $plate->id, 'device_lot_id' => $lotPlate->id, 'quantity' => 1],
            ['product_template_id' => $screw->id, 'device_lot_id' => $lotScrew->id, 'quantity' => 10],
        ], occurredAt: $tEvent->copy()->subHours(3));

        $workflow->receiveAtHospital($surgery, $transit, $hospitalCase, [
            ['product_template_id' => $plate->id, 'device_lot_id' => $lotPlate->id, 'quantity' => 1],
            ['product_template_id' => $screw->id, 'device_lot_id' => $lotScrew->id, 'quantity' => 10],
        ], occurredAt: $tEvent->copy()->subHours(2));

        // 4) Consumo confirmado (1 PLATE, 7 SCREW -> AUD-002 FAIL +1)
        $workflow->recordConsumption($surgery, $hospitalCase, [
            ['product_template_id' => $plate->id, 'device_lot_id' => $lotPlate->id, 'quantity' => 1, 'disposition' => 'used'],
            ['product_template_id' => $screw->id, 'device_lot_id' => $lotScrew->id, 'quantity' => 7, 'disposition' => 'used'],
        ], occurredAt: $tEvent);

        // 5) Devolução (3 SCREW) + Inspeção aprovada -> warehouse final: 13 SCREW, 0 PLATE
        $workflow->recordReturn($surgery, $hospitalCase, $returnInspection, [
            ['product_template_id' => $screw->id, 'device_lot_id' => $lotScrew->id, 'quantity' => 3],
        ], occurredAt: $tEvent->copy()->addMinutes(30));

        $workflow->inspectReturn($surgery, $returnInspection, $warehouse, [
            ['product_template_id' => $screw->id, 'device_lot_id' => $lotScrew->id, 'quantity' => 3],
        ], true, 'Inspeção aprovada — embalagem íntegra.', occurredAt: $tEvent->copy()->addMinutes(45));

        // 6) Cobrança observada v1 (1 PLATE BRL 1200, 10 SCREW BRL 350 -> AUD-003 FAIL +3 / BRL 1050.00)
        $billSvc->recordRevision($surgery, 'OT-FAT-001', [
            ['product_template_id' => $plate->id, 'product_ref' => 'OT-PLATE', 'business_line_key' => 'OT-BL-PLATE', 'quantity' => '1', 'uom' => 'EA', 'unit_price' => '1200.00', 'currency' => 'BRL'],
            ['product_template_id' => $screw->id, 'product_ref' => 'OT-SCREW', 'business_line_key' => 'OT-BL-SCREW', 'quantity' => '10', 'uom' => 'EA', 'unit_price' => '350.00', 'currency' => 'BRL'],
        ], observedAt: $tEvent->copy()->addHour());

        // 7) Evidência privada vinculada ao caso
        $evidence = $evSvc->storeRawContent(
            content: 'Folha de sala sintética oficial OT-DEMO-001 (sem dados reais de paciente).',
            originalFilename: 'folha_sala_ot_demo_001.txt',
            extension: 'txt',
            mimeType: 'text/plain',
        );
        $evSvc->linkToEntity($evidence, 'surgery', $surgery->id, 'surgical_sheet');

        // 8) Run 1 do Motor Determinístico
        $engine->runForSurgery($surgery, $tAudit, 'on_demand');
    }

    private function seedTenantB(): void
    {
        $tenantB = Tenant::firstOrCreate(
            ['slug' => 'tenant-demo-b'],
            ['name' => 'Tenant Demo B (Isolamento)', 'active' => true]
        );

        $adminB = User::firstOrCreate(
            ['email' => 'demo.admin.b@ortotraceability.local'],
            [
                'tenant_id' => $tenantB->id,
                'name'      => 'Admin Demo B',
                'password'  => Hash::make('DemoPass#2026'),
                'role'      => 'admin',
            ]
        );

        Auth::setUser($adminB);

        $distB = Organization::firstOrCreate(
            ['code' => 'OT-DIST-B'],
            ['name' => 'Distribuidor Sintético B', 'kind' => 'distributor']
        );

        $whB = Location::firstOrCreate(
            ['code' => 'OT-WH-B'],
            ['organization_id' => $distB->id, 'name' => 'Almoxarifado Isolado B', 'kind' => 'warehouse']
        );

        $prodB = ProductTemplate::firstOrCreate(
            ['codigo' => 'OT-SCREW-B'],
            [
                'nome'                => 'Parafuso Isolado Tenant B',
                'fabricante'          => 'OtherSynthetic',
                'tipo'                => 'implante_esteril',
                'categoria'           => 'trauma',
                'requer_lote'         => true,
                'requer_numero_serie' => false,
            ]
        );

        $lotB = DeviceLot::firstOrCreate(
            ['product_template_id' => $prodB->id, 'lot_code' => 'S001'],
            ['expiry_date' => '2030-01-01', 'status' => 'active']
        );

        app(CustodyLedgerService::class)->recordReceipt($whB, [[
            'product_template_id' => $prodB->id,
            'device_lot_id'       => $lotB->id,
            'quantity'            => 5,
        ]], idempotencyKey: 'ot-demo-b-receipt', occurredAt: Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    }
}
