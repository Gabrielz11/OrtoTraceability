<?php

namespace App\Modules\AuditEngine\Application\Services;

use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Import\Application\Services\CsvSecurityValidator;
use App\Modules\Traceability\Domain\Models\BalanceProjection;

/**
 * Tenant-scoped CSV report exporter with spreadsheet Formula Injection neutralization (P0-13, BR-024, AT-29).
 */
class ReportExportService
{
    public function __construct(
        private readonly SecurityAuditService $securityAudit,
    ) {}

    /**
     * @return array{filename: string, content: string, row_count: int}
     */
    public function exportFindingsCsv(?string $status = null, ?string $outcome = null): array
    {
        $query = Finding::with(['surgery', 'occurrences' => fn ($q) => $q->latest('id')])
            ->latest('updated_at');

        if ($status) {
            $query->where('current_status', $status);
        }
        if ($outcome) {
            $query->where('last_outcome', $outcome);
        }

        $findings = $query->get();

        $headers = [
            'finding_id',
            'surgery_id',
            'procedure',
            'hospital',
            'rule_key',
            'subject_key',
            'last_outcome',
            'severity',
            'current_status',
            'reopened_count',
            'potential_amount',
            'currency',
            'explanation',
            'exported_at_utc',
        ];

        $exportedAt = now()->utc()->toISOString();
        $rows = [];

        foreach ($findings as $f) {
            $latestOcc = $f->occurrences->first();
            $rows[] = [
                (string) $f->id,
                (string) $f->surgery_id,
                (string) ($f->surgery?->procedimento ?? ''),
                (string) ($f->surgery?->hospital ?? ''),
                (string) $f->rule_key,
                (string) $f->subject_key,
                (string) $f->last_outcome,
                (string) $f->severity,
                (string) $f->current_status,
                (string) $f->reopened_count,
                $latestOcc?->potential_amount !== null ? (string) $latestOcc->potential_amount : '',
                (string) ($latestOcc?->currency ?? ''),
                (string) ($latestOcc?->explanation ?? ''),
                $exportedAt,
            ];
        }

        $csv = $this->buildSafeCsv($headers, $rows);

        $this->securityAudit->record(
            stream: 'report_export',
            action: 'report.exported',
            subjectType: 'findings_csv',
            subjectId: 'batch',
            payload: [
                'report_type' => 'findings',
                'row_count'   => count($rows),
                'status'      => $status,
                'outcome'     => $outcome,
            ],
        );

        return [
            'filename'  => 'ortotraceability-findings-' . now()->utc()->format('Ymd-His') . '.csv',
            'content'   => $csv,
            'row_count' => count($rows),
        ];
    }

    /**
     * @return array{filename: string, content: string, row_count: int}
     */
    public function exportBalancesCsv(): array
    {
        $balances = BalanceProjection::with(['product', 'lot', 'serializedUnit', 'location.organization'])
            ->where('quantity', '>', 0)
            ->orderBy('custody_state')
            ->orderBy('location_id')
            ->orderBy('surgery_id')
            ->get();

        $headers = [
            'bucket_key',
            'product_code',
            'product_name',
            'lot_code',
            'serial_number',
            'organization',
            'location',
            'custody_state',
            'quantity',
            'exported_at_utc',
            // Colunas novas entram no final, para não deslocar as que já são lidas por posição.
            'surgery_id',
        ];

        $exportedAt = now()->utc()->toISOString();
        $rows = [];

        foreach ($balances as $b) {
            $rows[] = [
                (string) $b->bucket_key,
                (string) ($b->product?->codigo ?? ''),
                (string) ($b->product?->nome ?? ''),
                (string) ($b->lot?->lot_code ?? ''),
                (string) ($b->serializedUnit?->serial_number ?? ''),
                (string) ($b->location?->organization?->name ?? ''),
                (string) ($b->location?->name ?? ''),
                (string) $b->custody_state,
                (string) $b->quantity,
                $exportedAt,
                (string) ($b->surgery_id ?? ''),
            ];
        }

        $csv = $this->buildSafeCsv($headers, $rows);

        $this->securityAudit->record(
            stream: 'report_export',
            action: 'report.exported',
            subjectType: 'balances_csv',
            subjectId: 'batch',
            payload: [
                'report_type' => 'balances',
                'row_count'   => count($rows),
            ],
        );

        return [
            'filename'  => 'ortotraceability-balances-' . now()->utc()->format('Ymd-His') . '.csv',
            'content'   => $csv,
            'row_count' => count($rows),
        ];
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, string>> $rows
     */
    private function buildSafeCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);

        foreach ($rows as $row) {
            $sanitized = array_map(
                fn ($cell) => CsvSecurityValidator::sanitizeForExport((string) $cell),
                $row
            );
            fputcsv($handle, $sanitized);
        }

        rewind($handle);
        $content = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $content;
    }
}
