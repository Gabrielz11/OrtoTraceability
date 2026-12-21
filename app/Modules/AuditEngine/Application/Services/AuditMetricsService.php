<?php

namespace App\Modules\AuditEngine\Application\Services;

use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingOccurrence;
use Illuminate\Support\Carbon;

/**
 * Consolidated deterministic audit metrics with strict separation between FAIL and UNKNOWN (P0-13, BR-024, AT-29).
 * Monetary potential divergence is aggregated per currency using BCMath (never summing mixed currencies).
 */
class AuditMetricsService
{
    public const ALLOWED_PERIODS = ['30d', '90d', 'all'];

    /**
     * @return array{
     *   period: string,
     *   period_start: string|null,
     *   calculated_at: string,
     *   open_fail: int,
     *   open_unknown: int,
     *   awaiting_review: int,
     *   resolved_count: int,
     *   accepted_exceptions: int,
     *   reopened_count: int,
     *   runs_total: int,
     *   runs_pass: int,
     *   runs_fail: int,
     *   runs_unknown: int,
     *   potential_amount_by_currency: array<string, string>
     * }
     */
    public function consolidate(string $period = '30d'): array
    {
        $normalizedPeriod = in_array($period, self::ALLOWED_PERIODS, true) ? $period : '30d';
        $now = now()->utc();
        $since = match ($normalizedPeriod) {
            '30d'   => $now->copy()->subDays(30),
            '90d'   => $now->copy()->subDays(90),
            default => null,
        };

        $findingBase = Finding::query();
        if ($since) {
            $findingBase->where('updated_at', '>=', $since);
        }

        $openStatuses = ['open', 'investigating', 'awaiting_review'];

        $openFail = (clone $findingBase)
            ->whereIn('current_status', $openStatuses)
            ->where('last_outcome', 'FAIL')
            ->count();

        $openUnknown = (clone $findingBase)
            ->whereIn('current_status', $openStatuses)
            ->where('last_outcome', 'UNKNOWN')
            ->count();

        $awaitingReview = (clone $findingBase)
            ->where('current_status', 'awaiting_review')
            ->count();

        $resolvedCount = (clone $findingBase)
            ->where('current_status', 'resolved')
            ->count();

        $acceptedExceptions = (clone $findingBase)
            ->where('current_status', 'accepted_exception')
            ->count();

        $reopenedCount = (clone $findingBase)
            ->where('reopened_count', '>', 0)
            ->count();

        $runBase = AuditRun::query();
        if ($since) {
            $runBase->where('created_at', '>=', $since);
        }

        $runsTotal   = (clone $runBase)->count();
        $runsPass    = (clone $runBase)->where('overall_outcome', 'PASS')->count();
        $runsFail    = (clone $runBase)->where('overall_outcome', 'FAIL')->count();
        $runsUnknown = (clone $runBase)->where('overall_outcome', 'UNKNOWN')->count();

        // Impacto financeiro potencial apenas de achados abertos FAIL, agrupado por moeda (BCMath)
        $openFailFindings = (clone $findingBase)
            ->whereIn('current_status', $openStatuses)
            ->where('last_outcome', 'FAIL')
            ->get(['id', 'last_run_id']);

        $potentialByCurrency = [];
        foreach ($openFailFindings as $f) {
            if (!$f->last_run_id) {
                continue;
            }
            $occ = FindingOccurrence::where('finding_id', $f->id)
                ->where('audit_run_id', $f->last_run_id)
                ->where('outcome', 'FAIL')
                ->whereNotNull('potential_amount')
                ->whereNotNull('currency')
                ->first(['potential_amount', 'currency']);

            if ($occ) {
                $cur = strtoupper((string) $occ->currency);
                $potentialByCurrency[$cur] = bcadd(
                    $potentialByCurrency[$cur] ?? '0.0000',
                    (string) $occ->potential_amount,
                    4
                );
            }
        }
        ksort($potentialByCurrency);

        return [
            'period'                       => $normalizedPeriod,
            'period_start'                 => $since?->toISOString(),
            'calculated_at'                => $now->toISOString(),
            'open_fail'                    => $openFail,
            'open_unknown'                 => $openUnknown,
            'awaiting_review'              => $awaitingReview,
            'resolved_count'               => $resolvedCount,
            'accepted_exceptions'          => $acceptedExceptions,
            'reopened_count'               => $reopenedCount,
            'runs_total'                   => $runsTotal,
            'runs_pass'                    => $runsPass,
            'runs_fail'                    => $runsFail,
            'runs_unknown'                 => $runsUnknown,
            'potential_amount_by_currency' => $potentialByCurrency,
        ];
    }
}
