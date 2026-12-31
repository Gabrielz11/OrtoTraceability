<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\Evidence\Application\Services\EvidenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/**
 * As respostas JSON de achados e importações não carregam dados de paciente, médico,
 * e-mail de usuário nem caminhos internos de arquivo.
 */
class FindingsAndImportsPrivacyTest extends TestCase
{
    use BuildsCustodyScenario;
    use RefreshDatabase;

    private const SECRETS = ['PACIENTE-SIGILOSO', 'MEDICO-SIGILOSO', 'OBSERVACAO-SIGILOSA', 'sigiloso.test'];

    private const FORBIDDEN_KEYS = ['paciente', 'medico', 'observacoes', 'email', 'role', 'storage_key', 'storage_disk'];

    private const SURGERY_FIELDS = ['data_hora', 'hospital', 'id', 'procedimento', 'status'];

    private const PAGINATOR_KEYS = [
        'current_page', 'data', 'first_page_url', 'from', 'last_page', 'last_page_url', 'links',
        'next_page_url', 'path', 'per_page', 'prev_page_url', 'to', 'total',
    ];

    public static function prefixes(): array
    {
        return ['web' => [''], 'api' => ['/api']];
    }

    #[DataProvider('prefixes')]
    public function test_findings_json_carries_no_personal_data_or_file_paths(string $prefix): void
    {
        Storage::fake('local');
        $this->buildCustodyScenario();
        $this->user->update(['email' => 'autor@sigiloso.test']);
        $reviewer = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'auditor', 'email' => 'revisor@sigiloso.test']);
        $this->surgery->update([
            'paciente'    => 'PACIENTE-SIGILOSO',
            'medico'      => 'MEDICO-SIGILOSO',
            'observacoes' => 'OBSERVACAO-SIGILOSA',
        ]);
        app(DeterministicAuditEngineService::class)->runForSurgery($this->surgery->fresh(), now());
        $finding = Finding::firstOrFail();
        $evidence = app(EvidenceService::class)->storeRawContent('Laudo sintetico', 'laudo.txt', 'txt', 'text/plain');

        $investigate = $this->postJson("{$prefix}/findings/{$finding->id}/investigate")->assertOk();
        $propose = $this->postJson("{$prefix}/findings/{$finding->id}/resolutions", [
            'resolution_type'    => 'accepted_exception',
            'justification'      => 'Justificativa sintetica do teste.',
            'evidence_object_id' => $evidence->id,
        ])->assertStatus(201);

        $this->actingAs($reviewer);
        $review = $this->postJson("{$prefix}/findings/resolutions/{$propose->json('resolution.id')}/review", [
            'decision' => 'rejected',
            'notes'    => 'Revisao sintetica.',
        ])->assertOk();

        $index = $this->getJson("{$prefix}/findings")->assertOk();
        $show = $this->getJson("{$prefix}/findings/{$finding->id}")->assertOk();

        $this->assertClean($investigate, $propose, $review, $index, $show);

        $this->assertSame(['finding'], array_keys($investigate->json()));
        $this->assertSame(['resolution'], array_keys($propose->json()));
        $this->assertSame(['decision'], array_keys($review->json()));
        $this->assertSame(['summary', 'findings'], array_keys($index->json()));
        $this->assertSame(['finding'], array_keys($show->json()));
        $this->assertEqualsCanonicalizing(self::PAGINATOR_KEYS, array_keys($index->json('findings')));

        // A ordem da lista varia entre bancos: procura o achado que recebeu a resolução.
        $position = array_search($finding->id, array_column($index->json('findings.data'), 'id'), true);
        $this->assertNotFalse($position);

        $this->assertFields(self::SURGERY_FIELDS, $index, "findings.data.{$position}.surgery");
        $this->assertFields(self::SURGERY_FIELDS, $show, 'finding.surgery');
        $this->assertFields(['id', 'name'], $index, "findings.data.{$position}.resolutions.0.proposer");
        $this->assertFields(['id', 'name'], $index, "findings.data.{$position}.resolutions.0.reviewer");
        $this->assertFields(['id', 'name'], $show, 'finding.resolutions.0.proposer');
        $this->assertFields(['id', 'name'], $show, 'finding.resolutions.0.reviewer');
        $this->assertFields(['id', 'name'], $show, 'finding.review_decisions.0.reviewer');
        $this->assertFields(['id', 'name'], $propose, 'resolution.proposer');
        $this->assertFields(['id', 'name'], $review, 'decision.reviewer');

        // O que a resposta já trazia continua lá.
        $this->assertSame('laudo.txt', $show->json('finding.resolutions.0.evidence.original_filename'));
        $this->assertNotEmpty($show->json('finding.occurrences.0.audit_run.input_snapshot_hash'));
        $this->assertNotEmpty($index->json("findings.data.{$position}.last_run.input_snapshot"));
    }

    #[DataProvider('prefixes')]
    public function test_imports_json_identifies_users_by_id_and_name_only(string $prefix): void
    {
        $this->buildCustodyScenario();
        $this->user->update(['email' => 'autor@sigiloso.test']);
        $csv = "codigo,nome,fabricante,tipo,categoria\nPRIV-1,Item,Fab,consumivel,trauma\n";

        $stage = $this->post("{$prefix}/imports/stage", [
            'import_type' => 'products',
            'csv_file'    => UploadedFile::fake()->createWithContent('produtos.csv', $csv),
        ], ['Accept' => 'application/json'])->assertStatus(201);
        $id = $stage->json('batch.id');

        $commit = $this->postJson("{$prefix}/imports/{$id}/commit")->assertOk();
        $index = $this->getJson("{$prefix}/imports")->assertOk();
        $show = $this->getJson("{$prefix}/imports/{$id}")->assertOk();

        $this->assertClean($stage, $commit, $index, $show);

        foreach ([$stage, $commit, $show] as $response) {
            $this->assertSame(['batch'], array_keys($response->json()));
            $this->assertSame('PRIV-1', $response->json('batch.records.0.raw_payload.codigo'));
        }
        $this->assertSame(['batches'], array_keys($index->json()));
        $this->assertEqualsCanonicalizing(self::PAGINATOR_KEYS, array_keys($index->json('batches')));

        foreach (['uploader', 'committer'] as $role) {
            $this->assertFields(['id', 'name'], $index, "batches.data.0.{$role}");
            $this->assertFields(['id', 'name'], $show, "batch.{$role}");
        }
    }

    private function assertClean(TestResponse ...$responses): void
    {
        foreach ($responses as $response) {
            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
            $this->assertSame([], array_values(array_intersect(self::FORBIDDEN_KEYS, $this->keysOf($response->json()))));
        }
    }

    private function assertFields(array $fields, TestResponse $response, string $path): void
    {
        $this->assertIsArray($response->json($path), $path);
        $this->assertEqualsCanonicalizing($fields, array_keys($response->json($path)), $path);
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
