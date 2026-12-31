<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Traceability\Domain\Models\CustodyEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/**
 * POST /evidence só vincula a cirurgia ou evento de custódia do tenant do usuário.
 * Pedido recusado não deixa evidência, vínculo nem arquivo.
 */
class EvidenceLinkValidationTest extends TestCase
{
    use BuildsCustodyScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->buildCustodyScenario();
        $this->stock(1);
    }

    public static function invalidLinks(): array
    {
        return [
            'tipo não aceito' => [['entity_type' => 'material', 'entity_id' => 'surgery'], 'entity_type'],
            'id inexistente' => [['entity_type' => 'surgery', 'entity_id' => 999999], 'entity_id'],
            'evento inexistente' => [['entity_type' => 'custody_event', 'entity_id' => 999999], 'entity_id'],
            'id não numérico' => [['entity_type' => 'surgery', 'entity_id' => 'abc'], 'entity_id'],
            'tipo sem id' => [['entity_type' => 'surgery'], 'entity_id'],
            'id sem tipo' => [['entity_id' => 'surgery'], 'entity_type'],
        ];
    }

    #[DataProvider('invalidLinks')]
    public function test_invalid_link_is_refused_before_the_file_is_stored(array $payload, string $field): void
    {
        $this->assertRefused($this->resolve($payload), $field);
    }

    public static function entityTypes(): array
    {
        return ['cirurgia' => ['surgery'], 'evento de custódia' => ['custody_event']];
    }

    #[DataProvider('entityTypes')]
    public function test_entity_of_another_tenant_is_refused(string $type): void
    {
        $payload = $this->resolve(['entity_type' => $type, 'entity_id' => $type]);
        $tenantB = Tenant::create(['slug' => 'tenant-b-link', 'name' => 'Tenant B Link', 'active' => true]);
        $this->actingAs(User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']));

        $this->assertRefused($payload, 'entity_id');
    }

    public function test_deleted_surgery_is_refused(): void
    {
        $this->surgery->delete();

        $this->assertRefused(['entity_type' => 'surgery', 'entity_id' => $this->surgery->id], 'entity_id');
    }

    #[DataProvider('entityTypes')]
    public function test_entity_of_the_own_tenant_is_linked(string $type): void
    {
        $payload = $this->resolve(['entity_type' => $type, 'entity_id' => $type]);

        $id = $this->upload($payload)->assertCreated()->json('id');

        $this->assertDatabaseHas('evidence_links', $payload + ['evidence_object_id' => $id, 'tenant_id' => $this->tenant->id]);
    }

    public function test_file_without_link_is_still_stored(): void
    {
        $this->upload([])->assertCreated();

        $this->assertDatabaseCount('evidence_objects', 1);
        $this->assertDatabaseCount('evidence_links', 0);
    }

    /** `'entity_id' => 'surgery'|'custody_event'` vira o id real do registro do cenário. */
    private function resolve(array $payload): array
    {
        $ids = ['surgery' => $this->surgery->id, 'custody_event' => CustodyEvent::value('id')];

        if (isset($ids[$payload['entity_id'] ?? null])) {
            $payload['entity_id'] = $ids[$payload['entity_id']];
        }

        return $payload;
    }

    private function upload(array $payload)
    {
        return $this->postJson(route('evidence.store'), $payload + [
            'file' => UploadedFile::fake()->createWithContent('folha.txt', 'Folha de sala sintetica'),
        ]);
    }

    private function assertRefused(array $payload, string $field): void
    {
        $auditBefore = DB::table('security_audit_events')->count();

        $this->upload($payload)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('evidence_objects', 0);
        $this->assertDatabaseCount('evidence_links', 0);
        $this->assertSame($auditBefore, DB::table('security_audit_events')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
