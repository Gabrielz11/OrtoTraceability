<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class EvidenceAndSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $userA;
    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenantA = Tenant::ensureDefault();
        $this->tenantB = Tenant::create([
            'slug'   => 'tenant-b-ev',
            'name'   => 'Tenant B Evidence',
            'active' => true,
        ]);

        $this->userA = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role' => 'admin']);
        $this->userB = User::factory()->create(['tenant_id' => $this->tenantB->id, 'role' => 'admin']);
    }

    /**
     * AT-16: Upload válido, verificação SHA-256, detecção de adulteração no disco,
     * bloqueio de download por outro tenant, bloqueio de path traversal / malicioso e log sem PHI.
     */
    public function test_at16_evidence_integrity_security_and_tenant_isolation(): void
    {
        $this->actingAs($this->userA);
        $service = app(EvidenceService::class);

        // 1) Bloqueia path traversal e payload executável
        try {
            $service->storeRawContent('ok', '../../etc/passwd.txt', 'txt', 'text/plain');
            $this->fail('Path traversal deveria ser bloqueado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('path traversal', mb_strtolower($e->getMessage()));
        }

        try {
            $service->storeRawContent('<?php echo "pwn";', 'shell.txt', 'txt', 'text/plain');
            $this->fail('Payload PHP deveria ser bloqueado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('executável', mb_strtolower($e->getMessage()));
        }

        // 2) Upload válido via endpoint autenticado
        $surgery = Surgery::factory()->create();
        $file = UploadedFile::fake()->createWithContent('guia_autorizacao.txt', "Guia sintetica OT-DEMO-001\nItem: SCREW x6");
        $uploadRes = $this->postJson(route('evidence.store'), [
            'file'        => $file,
            'entity_type' => 'surgery',
            'entity_id'   => $surgery->id,
            'link_type'   => 'authorization_doc',
        ]);
        $uploadRes->assertCreated();
        $evidenceId = $uploadRes->json('id');

        // 3) Download autorizado pelo Tenant A retorna 200 e grava log de acesso
        $this->get(route('evidence.download', $evidenceId))
            ->assertOk()
            ->assertHeader('X-Evidence-SHA256', $uploadRes->json('sha256'));

        // 4) Tentativa de download pelo Tenant B é negada (404 pelo escopo multi-tenant)
        $this->actingAs($this->userB);
        $this->get(route('evidence.download', $evidenceId))->assertNotFound();

        // 5) Adulteração do arquivo no disco privado é detectada na recuperação
        $this->actingAs($this->userA);
        $evidence = \App\Modules\Evidence\Domain\Models\EvidenceObject::findOrFail($evidenceId);
        Storage::disk('local')->put($evidence->storage_key, 'CONTEUDO ADULTERADO NO DISCO');

        try {
            $service->retrieveAndVerify($evidence);
            $this->fail('Adulteração no disco deveria lançar RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SHA-256', $e->getMessage());
        }

        $this->get(route('evidence.download', $evidenceId))->assertStatus(409);
    }

    /**
     * AT-17: Cadeia de hashes verificável, redaction de PHI, bloqueio append-only no banco
     * e detecção de corrupção intermediária pelo verificador.
     */
    public function test_at17_security_audit_hash_chain_redaction_and_tamper_detection(): void
    {
        $this->actingAs($this->userA);
        $audit = app(SecurityAuditService::class);

        $e1 = $audit->record('governance', 'case.created', 'surgery', '1', ['paciente' => 'Nome Sensivel', 'ref' => 'OT-DEMO-001']);
        $e2 = $audit->record('governance', 'authorization.confirmed', 'authorization', '1', ['revision' => 1]);
        $e3 = $audit->record('governance', 'audit.completed', 'audit_run', '1', ['outcome' => 'FAIL']);

        // PHI redigido automaticamente
        $this->assertSame('[REDACTED]', $e1->payload['paciente']);
        $this->assertSame('OT-DEMO-001', $e1->payload['ref']);

        // Cadeia íntegra
        $check = $audit->verifyStream($this->tenantA->id, 'governance');
        $this->assertTrue($check['valid']);
        $this->assertSame(3, $check['checked']);
        $this->assertEmpty($check['errors']);

        // Trigger SQL bloqueia mutação direta
        try {
            DB::table('security_audit_events')->where('id', $e2->id)->update(['action' => 'forged']);
            $this->fail('Trigger deveria bloquear UPDATE em security_audit_events.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Append-only violation', $e->getMessage());
        }

        // Simulação de atacante com privilégio DBA que remove o trigger e altera o nó intermediário e2
        DB::unprepared('DROP TRIGGER IF EXISTS trg_security_audit_events_no_update;');
        DB::table('security_audit_events')->where('id', $e2->id)->update(['action' => 'tampered.action']);

        $afterTamper = $audit->verifyStream($this->tenantA->id, 'governance');
        $this->assertFalse($afterTamper['valid']);
        $this->assertNotEmpty($afterTamper['errors']);
    }
}
