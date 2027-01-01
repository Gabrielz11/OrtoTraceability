<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Import\Domain\Models\ImportBatch;
use App\Modules\Import\Domain\Models\SourceRecord;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CsvImportColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => 'admin']));
    }

    private function upload(string $type, string $csv)
    {
        return $this->post(route('imports.stage'), [
            'import_type' => $type, 'csv_file' => UploadedFile::fake()->createWithContent('arquivo.csv', $csv),
        ], ['Accept' => 'application/json']);
    }

    public function test_unknown_columns_are_refused_by_name_and_nothing_is_stored(): void
    {
        $response = $this->upload('products', "codigo,nome,fabricante,tipo,categoria,paciente,tenant_id\nX-1,Item,Fab,consumivel,trauma,Nome Sigiloso,999\n")
            ->assertStatus(422);

        $this->assertStringContainsString('paciente, tenant_id', $response->json('message'));
        $this->assertStringNotContainsString('Nome Sigiloso', $response->getContent());
        $this->assertSame(0, ImportBatch::count() + SourceRecord::count());
    }

    public function test_every_documented_column_is_accepted(): void
    {
        $this->upload('products', "codigo;nome;fabricante;tipo;categoria;requer_lote;requer_numero_serie;\nX-1;Item;Fab;consumivel;trauma;1;0;\n")
            ->assertStatus(201)->assertJsonPath('batch.valid_rows', 1);
        $surgery = Surgery::factory()->create();
        $this->upload('billing_observations', "surgery_id,document_ref,business_line_key,product_code,quantity,unit_price,currency,line_type\n{$surgery->id},F-1,L1,X-9,1,2.00,BRL,charge\n")
            ->assertStatus(201);
    }

    public function test_an_identical_file_is_validated_again_until_it_is_committed(): void
    {
        $surgery = Surgery::factory()->create();
        $csv = "surgery_id,document_ref,business_line_key,product_code,quantity,unit_price,currency\n{$surgery->id},F-1,L1,X-9,1,2.00,BRL\n";

        $first = $this->upload('billing_observations', $csv)->assertJsonPath('batch.valid_rows', 0)->assertJsonPath('batch.rejected_rows', 1);
        ProductTemplate::create(['codigo' => 'X-9', 'nome' => 'Item', 'fabricante' => 'Fab', 'tipo' => 'consumivel', 'categoria' => 'trauma']);

        $second = $this->upload('billing_observations', $csv)
            ->assertJsonPath('batch.id', $first->json('batch.id'))
            ->assertJsonPath('batch.valid_rows', 1)->assertJsonPath('batch.rejected_rows', 0)
            ->assertJsonPath('batch.records.0.status', 'valid')->assertJsonPath('batch.records.0.error_messages', null);
        $this->assertSame([1, 1], [ImportBatch::count(), SourceRecord::count()]);

        $this->postJson(route('imports.commit', $second->json('batch.id')))->assertOk();
        $this->upload('billing_observations', $csv)->assertJsonPath('batch.status', 'committed')->assertJsonPath('batch.records.0.status', 'committed');
        $this->assertSame([1, 1], [ImportBatch::count(), BillingObservation::count()]);
    }
}
