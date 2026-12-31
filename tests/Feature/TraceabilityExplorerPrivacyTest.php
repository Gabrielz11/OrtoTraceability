<?php

namespace Tests\Feature;

use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\Evidence\Application\Services\EvidenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/**
 * A resposta JSON do Explorer serve rastreio de material: não carrega dados de paciente, médico ou usuário.
 */
class TraceabilityExplorerPrivacyTest extends TestCase
{
    use BuildsCustodyScenario;
    use RefreshDatabase;

    private const SECRETS = ['PACIENTE-SIGILOSO', 'MEDICO-SIGILOSO', 'OBSERVACAO-SIGILOSA', 'sigiloso@example.test'];

    private const FORBIDDEN_KEYS = ['paciente', 'medico', 'observacoes', 'email', 'storage_key', 'storage_disk'];

    public static function routes(): array
    {
        return [
            'api' => ['/api/traceability/explore'],
            'web' => ['/traceability/explorer'],
        ];
    }

    #[DataProvider('routes')]
    public function test_json_response_carries_no_patient_doctor_notes_or_email(string $url): void
    {
        Storage::fake('local');
        $this->buildCustodyScenario();
        $this->user->update(['email' => 'sigiloso@example.test']);
        $this->surgery->update([
            'paciente'    => 'PACIENTE-SIGILOSO',
            'medico'      => 'MEDICO-SIGILOSO',
            'observacoes' => 'OBSERVACAO-SIGILOSA',
        ]);

        $line = ['product_template_id' => $this->product->id, 'device_lot_id' => $this->lot->id, 'quantity' => 2];
        $this->ledger->recordReceipt($this->warehouse, [$line], idempotencyKey: 'privacy-rcpt');
        $this->workflow->dispatchToCase($this->surgery, $this->warehouse, $this->transit, [$line]);
        $this->workflow->receiveAtHospital($this->surgery, $this->transit, $this->hospital, [$line]);
        $this->workflow->recordConsumption($this->surgery, $this->hospital, [['quantity' => 1, 'disposition' => 'used'] + $line]);

        $evidences = app(EvidenceService::class);
        $evidence = $evidences->storeRawContent('Folha sintetica', 'folha.txt', 'txt', 'text/plain');
        $evidences->linkToEntity($evidence, 'surgery', $this->surgery->id, 'surgical_sheet');
        app(DeterministicAuditEngineService::class)->runForSurgery($this->surgery->fresh(), now());

        if ($url === '/api/traceability/explore') {
            Sanctum::actingAs($this->user);
        }

        $response = $this->getJson($url . '?q=SC-L1&type=lot')->assertOk();

        // Garante que todos os trechos que carregam cirurgia ou usuário vieram preenchidos.
        foreach (['timeline', 'balances', 'impacted_surgeries', 'findings', 'evidences'] as $key) {
            $this->assertNotEmpty($response->json($key), $key);
        }

        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->assertSame([], array_values(array_intersect(self::FORBIDDEN_KEYS, $this->keysOf($response->json()))));

        $surgeryFields = ['data_hora', 'hospital', 'id', 'procedimento', 'status'];
        foreach (['timeline.0.custody_event.actor' => ['id', 'name'], 'impacted_surgeries.0' => $surgeryFields, 'findings.0.surgery' => $surgeryFields] as $path => $fields) {
            $this->assertEqualsCanonicalizing($fields, array_keys($response->json($path)), $path);
        }

        $withSurgery = collect($response->json('timeline'))->firstWhere('custody_event.surgery_id', $this->surgery->id);
        $this->assertEqualsCanonicalizing($surgeryFields, array_keys($withSurgery['custody_event']['surgery']));

    }

    private function keysOf(array $data): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            $keys[] = (string) $key;
            if (is_array($value)) {
                $keys = array_merge($keys, $this->keysOf($value));
            }
        }

        return array_values(array_unique($keys));
    }
}
