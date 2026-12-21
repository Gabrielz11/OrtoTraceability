<?php

namespace App\Http\Controllers;

use App\Modules\AuditEngine\Application\Services\AuditMetricsService;
use App\Modules\AuditEngine\Application\Services\ReportExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function __construct(
        private readonly ReportExportService $exporter,
        private readonly AuditMetricsService $metrics,
    ) {}

    public function auditMetrics(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', '30d');
        return response()->json($this->metrics->consolidate($period));
    }

    public function exportFindings(Request $request): StreamedResponse
    {
        $export = $this->exporter->exportFindingsCsv(
            status: $request->query('status'),
            outcome: $request->query('outcome'),
        );

        return response()->streamDownload(function () use ($export) {
            echo $export['content'];
        }, $export['filename'], [
            'Content-Type'           => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function exportBalances(): StreamedResponse
    {
        $export = $this->exporter->exportBalancesCsv();

        return response()->streamDownload(function () use ($export) {
            echo $export['content'];
        }, $export['filename'], [
            'Content-Type'           => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
