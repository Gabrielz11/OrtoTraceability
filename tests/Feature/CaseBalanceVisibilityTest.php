<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCustodyScenario;
use Tests\TestCase;

/**
 * Com saldo por cirurgia há mais de uma linha para o mesmo lote e local: a cirurgia precisa aparecer.
 */
class CaseBalanceVisibilityTest extends TestCase
{
    use BuildsCustodyScenario, RefreshDatabase;

    private int $otherId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustodyScenario();
        $other = $this->makeSurgery();
        $this->otherId = $other->id;
        $this->stock(10);
        $this->sendToCase($this->surgery, $this->lines(2));
        $this->sendToCase($other, $this->lines(3));
    }

    public function test_explorer_shows_the_surgery_of_each_case_balance(): void
    {
        $html = $this->get(route('traceability.explorer', ['q' => 'SC-L1', 'type' => 'lot']))->assertOk()->getContent();

        $table = substr($html, $start = strpos($html, 'Saldos Atuais'), strpos($html, '</table>', $start) - $start);
        $this->assertStringContainsString('>Cirurgia</th>', $table);
        $this->assertStringContainsString(route('surgeries.show', $this->surgery->id), $table);
        $this->assertStringContainsString(route('surgeries.show', $this->otherId), $table);

        // A API devolve os saldos em JSON: a cirurgia vai identificada, sem dados do paciente.
        $balances = collect($this->getJson(route('traceability.explorer', ['q' => 'SC-L1', 'type' => 'lot']))->json('balances'))
            ->where('custody_state', 'case_custody');
        $this->assertSame([$this->surgery->id, $this->otherId], $balances->pluck('surgery_id')->values()->all());
        $this->assertStringNotContainsString('paciente', $balances->toJson());
    }

    public function test_balance_csv_adds_the_surgery_as_the_last_column(): void
    {
        $response = $this->get(route('reports.export.balances'))->assertOk();
        $content = ltrim($response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            ? $response->streamedContent()
            : $response->getContent(), "\xEF\xBB\xBF");
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_filter(preg_split('/\r?\n/', $content)));

        $this->assertSame(
            ['bucket_key', 'product_code', 'product_name', 'lot_code', 'serial_number', 'organization', 'location', 'custody_state', 'quantity', 'exported_at_utc', 'surgery_id'],
            $rows[0]
        );

        $surgeryByState = collect(array_slice($rows, 1))->map(fn ($row) => [$row[7], $row[10]])->all();
        $this->assertEqualsCanonicalizing(
            [['available', ''], ['case_custody', (string) $this->surgery->id], ['case_custody', (string) $this->otherId]],
            $surgeryByState
        );
    }
}
