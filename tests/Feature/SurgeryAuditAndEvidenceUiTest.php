<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Evidence\Domain\Models\EvidenceLink;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SurgeryAuditAndEvidenceUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_surgery_ui_integrates_evidence_billing_audit_run_rbac_and_tenant_isolation(): void
    {
        Storage::fake('local');

        $tenantA = Tenant::ensureDefault();
        $tenantB = Tenant::create(['slug' => 'tenant-b-sui', 'name' => 'Tenant B Surgery UI', 'active' => true]);

        $adminA          = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'admin']);
        $auditorA        = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'auditor']);
        $instrumentatorA = User::factory()->create(['tenant_id' => $tenantA->id, 'role' => 'instrumentator']);
        $adminB          = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']);

        $this->actingAs($adminA);

        $product = ProductTemplate::create([
            'codigo'     => 'SUI-SCREW',
            'nome'       => 'Parafuso UI Cirurgia',
            'fabricante' => 'DemoMed',
            'tipo'       => 'implante_esteril',
            'categoria'  => 'trauma',
        ]);

        $surgery = Surgery::factory()->create([
            'tenant_id'    => $tenantA->id,
            'paciente'     => 'P-SUI-001',
            'procedimento' => 'Osteossíntese UI',
        ]);

        // 1. Instrumentador pode anexar evidência, mas NÃO pode registrar cobrança nem rodar auditoria
        $this->actingAs($instrumentatorA)
            ->post(route('surgeries.evidence.store', $surgery), [
                'file'      => UploadedFile::fake()->createWithContent('folha_ui.txt', 'Folha de sala sintética UI'),
                'link_type' => 'surgical_sheet',
            ])
            ->assertRedirect();

        $this->assertSame(1, EvidenceObject::count());
        $this->assertSame(1, EvidenceLink::where('entity_type', 'surgery')->where('entity_id', $surgery->id)->count());

        $this->actingAs($instrumentatorA)
            ->post(route('surgeries.billing.store', $surgery), [
                'document_ref'        => 'FAT-UI-1',
                'product_template_id' => $product->id,
                'business_line_key'   => 'BL-1',
                'quantity'            => 2,
                'unit_price'          => 150.00,
                'currency'            => 'BRL',
                'line_type'           => 'charge',
            ])
            ->assertForbidden();

        $this->actingAs($instrumentatorA)
            ->post(route('surgeries.audit.run', $surgery))
            ->assertForbidden();

        // 2. Auditor consegue visualizar a cirurgia (sem controles operacionais proibidos), registrar cobrança (v1 e v2) e rodar auditoria determinística
        $this->actingAs($auditorA)
            ->get(route('surgeries.show', $surgery))
            ->assertOk()
            ->assertSee('folha_ui.txt')
            ->assertSee('Auditoria Determinística')
            ->assertDontSee('Editar Procedimento')
            ->assertDontSee('Adicionar Material do Estoque')
            ->assertDontSee('Cancelar Cirurgia');

        $this->actingAs($auditorA)
            ->post(route('surgeries.billing.store', $surgery), [
                'document_ref'        => 'FAT-UI-1',
                'product_template_id' => $product->id,
                'business_line_key'   => 'BL-1',
                'quantity'            => 2,
                'unit_price'          => 150.00,
                'currency'            => 'BRL',
                'line_type'           => 'charge',
            ])
            ->assertRedirect();

        $billingV1 = BillingObservation::where('surgery_id', $surgery->id)
            ->where('revision', 1)
            ->firstOrFail();

        // Revisão v2 preserva v1 (superseded) e encadeia supersedes_id
        $this->actingAs($auditorA)
            ->post(route('surgeries.billing.store', $surgery), [
                'document_ref'        => 'FAT-UI-1',
                'product_template_id' => $product->id,
                'business_line_key'   => 'BL-1',
                'quantity'            => 1,
                'unit_price'          => 150.00,
                'currency'            => 'BRL',
                'line_type'           => 'charge',
                'revision_reason'     => 'Retificação após conferência documental',
            ])
            ->assertRedirect();

        $this->assertSame(2, BillingObservation::where('surgery_id', $surgery->id)->count());
        $this->assertSame('superseded', $billingV1->fresh()->document_state);

        $billingV2 = BillingObservation::where('surgery_id', $surgery->id)
            ->where('revision', 2)
            ->firstOrFail();
        $this->assertSame($billingV1->id, $billingV2->supersedes_id);
        $this->assertSame('confirmed', $billingV2->document_state);
        $this->assertSame('Retificação após conferência documental', $billingV2->revision_reason);

        $this->actingAs($auditorA)
            ->post(route('surgeries.audit.run', $surgery))
            ->assertRedirect();

        $this->assertSame(1, AuditRun::where('surgery_id', $surgery->id)->count());

        // 3. Tenant B não pode visualizar nem rodar auditoria na cirurgia do Tenant A
        $this->actingAs($adminB)
            ->get(route('surgeries.show', $surgery))
            ->assertNotFound();

        $this->actingAs($adminB)
            ->post(route('surgeries.audit.run', $surgery))
            ->assertNotFound();
    }
}
