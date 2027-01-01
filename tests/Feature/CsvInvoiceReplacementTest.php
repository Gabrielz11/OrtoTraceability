<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Import\Domain\Models\ImportBatch;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A importação CSV só substitui uma fatura vigente depois de mostrada e autorizada. */
class CsvInvoiceReplacementTest extends TestCase
{
    use RefreshDatabase;

    private Surgery $surgery;
    private ProductTemplate $screw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['tenant_id' => Tenant::ensureDefault()->id, 'role' => 'auditor']));
        $this->surgery = Surgery::factory()->create();
        $this->screw = ProductTemplate::create([
            'codigo' => 'GF-PARAF', 'nome' => 'Parafuso Demo', 'fabricante' => 'DemoMed', 'tipo' => 'implante_esteril', 'categoria' => 'trauma',
        ]);
    }

    /** @param array<string,string> $documents documento => quantidade */
    private function stage(array $documents, string $suffix = ''): ImportBatch
    {
        $csv = "surgery_id,document_ref,business_line_key,product_code,quantity,unit_price,currency\n";
        foreach ($documents as $document => $quantity) {
            $csv .= "{$this->surgery->id},{$document},L1,GF-PARAF,{$quantity},350.00,BRL\n";
        }

        $this->post(route('imports.stage'), [
            'import_type' => 'billing_observations',
            'csv_file'    => UploadedFile::fake()->createWithContent('faturas.csv', $csv . $suffix),
        ])->assertSessionHas('success');

        return ImportBatch::latest('id')->firstOrFail();
    }

    private function correctOnScreen(string $quantity): BillingObservation
    {
        $current = $this->current('FAT-1');
        $this->post(route('surgeries.billing.store', $this->surgery), [
            'document_ref'    => 'FAT-1',
            'supersedes_id'   => $current->id,
            'revision_reason' => 'Retificação',
            'lines'           => [['product_template_id' => $this->screw->id, 'business_line_key' => 'L1', 'quantity' => $quantity, 'unit_price' => '350.00', 'currency' => 'BRL', 'line_type' => 'charge']],
        ])->assertSessionHas('success');

        return $this->current('FAT-1');
    }

    private function current(string $document): BillingObservation
    {
        return BillingObservation::with('lines')->where('external_document_ref', $document)->where('document_state', 'confirmed')->sole();
    }

    private function commit(ImportBatch $batch, array $data = [])
    {
        return $this->post(route('imports.commit', $batch), $data);
    }

    private function authorization(BillingObservation ...$shown): array
    {
        return ['authorize_replacement' => '1', 'replacement_reason' => 'Arquivo do hospital', 'replaces' => array_map(fn ($o) => $o->id, $shown)];
    }

    public function test_old_file_does_not_change_an_invoice_corrected_on_screen(): void
    {
        $this->commit($this->stage(['FAT-1' => '8']))->assertSessionHas('success');
        $corrected = $this->correctOnScreen('7');

        // O arquivo idêntico devolve o lote já efetivado; o mesmo conteúdo em outro arquivo é um lote novo.
        $this->assertSame('committed', $this->stage(['FAT-1' => '8'])->status);
        $batch = $this->stage(['FAT-NOVA' => '1', 'FAT-1' => '8'], "\n");

        $this->get(route('imports.show', $batch))->assertOk()
            ->assertSee('FAT-1')
            ->assertSee('7.0000')
            ->assertSee('8.0000')
            ->assertSee('2450.0000')
            ->assertSee('surgery_ui')
            ->assertSee('name="replaces[]" value="' . $corrected->id . '"', false);

        foreach ([[], ['replacement_reason' => 'x', 'replaces' => [$corrected->id]], ['authorize_replacement' => '1', 'replaces' => [$corrected->id]]] as $incomplete) {
            $this->commit($batch, $incomplete)->assertSessionHas('error');
        }

        $this->assertSame($corrected->id, $this->current('FAT-1')->id);
        $this->assertSame(0, BillingObservation::where('external_document_ref', 'FAT-NOVA')->count(), 'gravação parcial');
        $this->assertSame('staged', $batch->fresh()->status);
    }

    public function test_authorized_replacement_records_the_reason_and_the_batch(): void
    {
        $this->commit($this->stage(['FAT-1' => '8']));
        $corrected = $this->correctOnScreen('7');
        $batch = $this->stage(['FAT-1' => '8'], "\n");

        $this->commit($batch, $this->authorization($corrected))->assertSessionHas('success');

        $current = $this->current('FAT-1');
        $this->assertSame([3, $corrected->id], [$current->revision, $current->supersedes_id]);
        $this->assertStringContainsString("lote #{$batch->id}", $current->revision_reason);
        $this->assertStringContainsString('Arquivo do hospital', $current->revision_reason);
    }

    public function test_change_between_review_and_confirmation_is_refused(): void
    {
        $this->commit($this->stage(['FAT-1' => '8']));
        $shown = $this->correctOnScreen('7');
        $batch = $this->stage(['FAT-1' => '8'], "\n");
        $later = $this->correctOnScreen('6');

        $this->commit($batch, $this->authorization($shown))->assertSessionHas('error');

        $this->assertSame($later->id, $this->current('FAT-1')->id);
        $this->assertSame('staged', $batch->fresh()->status);
    }

    public function test_document_that_appears_after_the_review_is_not_replaced(): void
    {
        // Na conferência não havia substituição; depois a fatura foi lançada com outro conteúdo.
        $batch = $this->stage(['FAT-1' => '8']);
        $this->get(route('imports.show', $batch))->assertOk()->assertDontSee('name="replaces[]"', false);
        $this->post(route('surgeries.billing.store', $this->surgery), [
            'document_ref' => 'FAT-1',
            'lines'        => [['product_template_id' => $this->screw->id, 'business_line_key' => 'L1', 'quantity' => '5', 'currency' => 'BRL', 'line_type' => 'charge']],
        ]);

        $this->commit($batch)->assertSessionHas('error');
        $this->assertSame(1, BillingObservation::count());
    }

    public function test_api_lists_replacements_only_when_there_are_any(): void
    {
        $this->commit($this->stage(['FAT-1' => '8']));
        $corrected = $this->correctOnScreen('7');
        $batch = $this->stage(['FAT-1' => '8'], "\n");

        $this->getJson(route('imports.show', $batch))->assertOk()->assertJsonPath('replacements.0.current_id', $corrected->id);
        $this->commit($batch, $this->authorization($corrected));
        $this->getJson(route('imports.show', $batch))->assertOk()->assertJsonMissingPath('replacements');
    }

    public function test_equal_content_needs_no_authorization(): void
    {
        $this->commit($this->stage(['FAT-1' => '8']));
        $batch = $this->stage(['FAT-1' => '8'], "\n");

        $this->get(route('imports.show', $batch))->assertDontSee('name="replaces[]"', false);
        $this->commit($batch)->assertSessionHas('success');

        $this->assertSame(1, BillingObservation::count());
    }
}
