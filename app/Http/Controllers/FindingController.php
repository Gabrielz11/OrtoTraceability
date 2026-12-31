<?php

namespace App\Http\Controllers;

use App\Http\Resources\FindingResolutionResource;
use App\Http\Resources\FindingResource;
use App\Http\Resources\FindingReviewDecisionResource;
use App\Modules\AuditEngine\Application\Services\FindingReviewService;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingResolution;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FindingController extends Controller
{
    public function __construct(
        private readonly FindingReviewService $reviewService,
    ) {}

    public function index(Request $request): View|JsonResponse
    {
        $query = Finding::with(['surgery', 'lastRun', 'resolutions.proposer', 'resolutions.reviewer'])
            ->orderByRaw("FIELD(severity, 'critical', 'high', 'warning', 'info')")
            ->latest('updated_at');

        // Fallback portável para SQLite (sem função FIELD)
        if ($query->getConnection()->getDriverName() !== 'mysql') {
            $query = Finding::with(['surgery', 'lastRun', 'resolutions.proposer', 'resolutions.reviewer'])
                ->orderByRaw("CASE severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'warning' THEN 3 ELSE 4 END")
                ->latest('updated_at');
        }

        if ($request->filled('status')) {
            $query->where('current_status', $request->string('status'));
        }
        if ($request->filled('severity')) {
            $query->where('severity', $request->string('severity'));
        }
        if ($request->filled('rule_key')) {
            $query->where('rule_key', $request->string('rule_key'));
        }
        if ($request->filled('outcome')) {
            $query->where('last_outcome', $request->string('outcome'));
        }

        $findings = $query->paginate(20)->withQueryString();

        $summary = [
            'open_fail'       => Finding::whereIn('current_status', ['open', 'investigating', 'awaiting_review'])->where('last_outcome', 'FAIL')->count(),
            'open_unknown'    => Finding::whereIn('current_status', ['open', 'investigating', 'awaiting_review'])->where('last_outcome', 'UNKNOWN')->count(),
            'awaiting_review' => Finding::where('current_status', 'awaiting_review')->count(),
            'reopened_total'  => Finding::where('reopened_count', '>', 0)->count(),
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'summary'  => $summary,
                'findings' => $findings->through(fn (Finding $finding) => (new FindingResource($finding))->resolve($request)),
            ]);
        }

        return view('findings.index', compact('findings', 'summary'));
    }

    public function show(Request $request, Finding $finding): View|JsonResponse
    {
        $finding->load([
            'surgery',
            'occurrences' => fn ($q) => $q->with('auditRun')->latest('id'),
            'resolutions' => fn ($q) => $q->with(['evidence', 'proposer', 'reviewer'])->latest('id'),
            'reviewDecisions' => fn ($q) => $q->with(['reviewer', 'resolution'])->latest('id'),
        ]);

        $availableEvidence = EvidenceObject::where('status', 'active')
            ->latest('id')
            ->limit(50)
            ->get();

        if ($request->expectsJson()) {
            return response()->json([
                'finding' => (new FindingResource($finding))->resolve($request),
            ]);
        }

        return view('findings.show', compact('finding', 'availableEvidence'));
    }

    public function investigate(Request $request, Finding $finding): RedirectResponse|JsonResponse
    {
        try {
            $updated = $this->reviewService->startInvestigation(
                finding: $finding,
                actor: $request->user(),
                notes: $request->input('notes'),
            );
        } catch (DomainException $e) {
            return $this->errorResponse($request, $e->getMessage(), 422);
        }

        if ($request->expectsJson()) {
            return response()->json(['finding' => (new FindingResource($updated))->resolve($request)], 200);
        }

        return back()->with('success', 'Investigação iniciada para o achado #' . $finding->id . '.');
    }

    public function proposeResolution(Request $request, Finding $finding): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'resolution_type'    => 'required|in:corrected_fact,accepted_exception,dismissed_false_positive',
            'justification'      => 'required|string|min:10|max:2000',
            'evidence_object_id' => 'nullable|integer',
        ]);

        $evidence = null;
        if (!empty($validated['evidence_object_id'])) {
            $evidence = EvidenceObject::find($validated['evidence_object_id']);
            if (!$evidence) {
                return $this->errorResponse($request, 'Evidência informada não encontrada no tenant autenticado.', 422);
            }
        }

        try {
            $resolution = $this->reviewService->proposeResolution(
                finding: $finding,
                author: $request->user(),
                resolutionType: $validated['resolution_type'],
                justification: $validated['justification'],
                evidence: $evidence,
            );
        } catch (DomainException $e) {
            return $this->errorResponse($request, $e->getMessage(), 422);
        }

        if ($request->expectsJson()) {
            return response()->json(['resolution' => (new FindingResolutionResource($resolution))->resolve($request)], 201);
        }

        return back()->with('success', 'Proposta de resolução registrada e encaminhada para revisão independente.');
    }

    public function reviewResolution(Request $request, FindingResolution $resolution): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'notes'    => 'required|string|min:5|max:2000',
        ]);

        try {
            $decision = $this->reviewService->reviewResolution(
                resolution: $resolution,
                reviewer: $request->user(),
                decision: $validated['decision'],
                notes: $validated['notes'],
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'segregação de funções') || str_contains($e->getMessage(), 'permissão')
                ? 403
                : 422;

            return $this->errorResponse($request, $e->getMessage(), $status);
        }

        if ($request->expectsJson()) {
            return response()->json(['decision' => (new FindingReviewDecisionResource($decision))->resolve($request)], 200);
        }

        return back()->with('success', 'Revisão registrada com sucesso (' . $validated['decision'] . ').');
    }

    private function errorResponse(Request $request, string $message, int $status): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return back()->with('error', $message)->withInput();
    }
}
