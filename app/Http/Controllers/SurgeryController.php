<?php

namespace App\Http\Controllers;

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\AuditEngine\Application\Services\DeterministicAuditEngineService;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Billing\Domain\Models\BillingObservation;
use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Evidence\Domain\Models\EvidenceLink;
use App\Modules\Kit\Domain\Models\KitTemplate;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Application\Services\SurgeryMaterialService;
use App\Modules\Surgery\Application\Services\SurgeryService;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Support\TenantRule;
use DomainException;
use Illuminate\Http\Request;

class SurgeryController extends Controller
{
    public function __construct(
        private readonly SurgeryService $surgeryService,
        private readonly SurgeryMaterialService $materialService,
        private readonly EvidenceService $evidenceService,
        private readonly BillingObservationService $billingService,
        private readonly DeterministicAuditEngineService $auditEngine,
    ) {}

    public function index(Request $request)
    {
        $query = Surgery::query();

        if ($request->status) {
            $query->where('status', $request->status);
        }

        $surgeries = $query->latest()->paginate(10)->withQueryString();
        return view('surgeries.index', compact('surgeries'));
    }

    public function create()
    {
        $kitProcedures = KitTemplate::where('ativo', true)
            ->distinct()
            ->pluck('procedimento')
            ->filter()
            ->values();

        return view('surgeries.create', compact('kitProcedures'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'data_hora'    => 'required|date',
            'procedimento' => 'nullable|string|max:255',
            'hospital'     => 'required|string|max:255',
            'plano_saude'  => 'nullable|string|max:255',
            'medico'       => 'required|string|max:255',
            'paciente'     => 'required|string|max:255',
            'status'       => 'required|in:agendada,realizada,cancelada',
            'observacoes'  => 'nullable|string',
        ]);

        $surgery = $this->surgeryService->store($validated);

        return redirect()->route('surgeries.show', $surgery)
            ->with('success', 'Cirurgia cadastrada com sucesso.');
    }

    public function show(Surgery $surgery)
    {
        $audits = AuditEvent::where('entity_type', 'surgery')
            ->where('entity_id', $surgery->id)
            ->latest()
            ->get();

        $available_materials = Material::where('status', 'em_estoque')->get();

        $available_stock = StockItem::with('productTemplate')
            ->where('status', 'em_estoque')
            ->where('quantidade', '>', 0)
            ->orderBy('id')
            ->get()
            ->filter(fn ($s) => !$s->isExpired())
            ->values();

        $kit_templates = KitTemplate::where('ativo', true)
            ->withCount('items')
            ->orderBy('nome')
            ->get();

        $catalog_products = ProductTemplate::where('ativo', true)
            ->orderBy('nome')
            ->get(['id', 'codigo', 'nome', 'fabricante']);

        $surgery->load(['materials', 'kits.kitTemplate', 'authorization.items']);

        $evidences = EvidenceLink::with('evidence')
            ->where('entity_type', 'surgery')
            ->where('entity_id', $surgery->id)
            ->latest('id')
            ->get()
            ->pluck('evidence')
            ->filter()
            ->unique('id')
            ->values();

        $billingObservations = BillingObservation::with('lines.product')
            ->where('surgery_id', $surgery->id)
            ->latest('id')
            ->get();

        $auditRuns = AuditRun::with('occurrences')
            ->where('surgery_id', $surgery->id)
            ->latest('id')
            ->get();

        $findings = Finding::where('surgery_id', $surgery->id)
            ->latest('updated_at')
            ->get();

        return view('surgeries.show', compact(
            'surgery',
            'audits',
            'available_materials',
            'available_stock',
            'kit_templates',
            'catalog_products',
            'evidences',
            'billingObservations',
            'auditRuns',
            'findings',
        ));
    }

    public function edit(Surgery $surgery)
    {
        $kitProcedures = KitTemplate::where('ativo', true)
            ->distinct()
            ->pluck('procedimento')
            ->filter()
            ->values();

        return view('surgeries.edit', compact('surgery', 'kitProcedures'));
    }

    public function update(Request $request, Surgery $surgery)
    {
        $validated = $request->validate([
            'data_hora'    => 'required|date',
            'procedimento' => 'nullable|string|max:255',
            'hospital'     => 'required|string|max:255',
            'plano_saude'  => 'nullable|string|max:255',
            'medico'       => 'required|string|max:255',
            'paciente'     => 'required|string|max:255',
            'status'       => 'required|in:agendada,realizada,cancelada',
            'observacoes'  => 'nullable|string',
        ]);

        $this->surgeryService->update($surgery, $validated);

        return redirect()->route('surgeries.show', $surgery)
            ->with('success', 'Cirurgia atualizada com sucesso.');
    }

    public function linkMaterial(Request $request, Surgery $surgery)
    {
        $request->validate(['material_id' => ['required', TenantRule::exists('material_items', softDeletes: true)]]);
        $material = Material::findOrFail($request->material_id);

        try {
            $this->materialService->linkMaterial($surgery, $material);
            return back()->with('success', 'Material vinculado com sucesso.');
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function linkStockItem(Request $request, Surgery $surgery)
    {
        $request->validate(['stock_item_id' => ['required', TenantRule::exists('stock_items', softDeletes: true)]]);
        $stockItem = StockItem::with('productTemplate')->findOrFail($request->stock_item_id);

        try {
            $this->materialService->linkFromStock($surgery, $stockItem);
            return back()->with('success', 'Material separado do estoque e vinculado à cirurgia.');
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function unlinkMaterial(Surgery $surgery, Material $material)
    {
        try {
            $this->materialService->unlinkMaterial($surgery, $material);
            return back()->with('success', 'Material desvinculado e devolvido ao estoque.');
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function markAsUsed(Request $request, Surgery $surgery, Material $material)
    {
        $request->validate([
            'justificativa_uso' => 'nullable|string|max:1000',
        ]);

        try {
            $this->materialService->markAsUsed($surgery, $material, $request->input('justificativa_uso'));
            return back()->with('success', 'Material marcado como implantado/usado.');
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function changeStatus(Request $request, Surgery $surgery)
    {
        $request->validate([
            'status' => 'required|in:agendada,realizada,cancelada',
        ]);

        // Pass existing surgery data + new status to the service so events are dispatched correctly
        $data = $surgery->only(['data_hora', 'procedimento', 'hospital', 'plano_saude', 'medico', 'paciente', 'observacoes']);
        $data['status'] = $request->status;

        $this->surgeryService->update($surgery, $data);

        return back()->with('success', 'Status da cirurgia atualizado.');
    }

    public function attachEvidence(Request $request, Surgery $surgery)
    {
        $validated = $request->validate([
            'file'      => 'required|file|max:10240',
            'link_type' => 'nullable|string|max:64',
        ]);

        try {
            $evidence = $this->evidenceService->storeUploadedFile(
                file: $request->file('file'),
                sourceSystem: 'surgery_ui',
            );
            $this->evidenceService->linkToEntity(
                evidence: $evidence,
                entityType: 'surgery',
                entityId: $surgery->id,
                linkType: $validated['link_type'] ?? 'surgical_sheet',
            );

            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence'])
                ->with('success', 'Evidência privada anexada com verificação SHA-256.');
        } catch (DomainException $e) {
            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence'])
                ->with('error', $e->getMessage());
        }
    }

    public function recordBilling(Request $request, Surgery $surgery)
    {
        $validated = $request->validate([
            'document_ref'        => 'required|string|max:100',
            'product_template_id' => 'required|integer',
            'business_line_key'   => 'required|string|max:100',
            'quantity'            => 'required|numeric|gt:0',
            'unit_price'          => 'nullable|numeric|gte:0',
            'currency'            => 'required|string|size:3',
            'line_type'           => 'required|in:charge,credit_reversal',
            'revision_reason'     => 'nullable|string|max:255',
        ]);

        $product = ProductTemplate::find($validated['product_template_id']);
        if (!$product) {
            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence'])
                ->with('error', 'Produto não encontrado no catálogo do tenant autenticado.');
        }

        $previous = BillingObservation::where('surgery_id', $surgery->id)
            ->where('external_document_ref', $validated['document_ref'])
            ->where('document_state', 'confirmed')
            ->latest('revision')
            ->first();

        try {
            $this->billingService->recordRevision(
                $surgery,
                $validated['document_ref'],
                [[
                    'product_template_id' => $product->id,
                    'product_ref'         => $product->codigo,
                    'business_line_key'   => $validated['business_line_key'],
                    'quantity'            => (string) $validated['quantity'],
                    'uom'                 => 'EA',
                    'unit_price'          => $validated['unit_price'] !== null && $validated['unit_price'] !== '' ? (string) $validated['unit_price'] : null,
                    'currency'            => strtoupper($validated['currency']),
                    'line_type'           => $validated['line_type'],
                ]],
                supersedes: $previous,
                revisionReason: $validated['revision_reason'] ?? null,
                sourceSystem: 'surgery_ui',
            );

            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence'])
                ->with('success', 'Observação de cobrança registrada com precisão decimal.');
        } catch (DomainException $e) {
            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence'])
                ->with('error', $e->getMessage());
        }
    }

    public function runAudit(Request $request, Surgery $surgery)
    {
        try {
            $run = $this->auditEngine->runForSurgery(
                surgery: $surgery,
                referenceTime: now()->utc(),
                trigger: 'on_demand',
            );

            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'audit_engine'])
                ->with('success', "Auditoria determinística #{$run->id} concluída — resultado geral: {$run->overall_outcome}.");
        } catch (DomainException $e) {
            return redirect()
                ->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'audit_engine'])
                ->with('error', $e->getMessage());
        }
    }

    public function destroy(Surgery $surgery)
    {
        try {
            $this->surgeryService->delete($surgery);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('surgeries.index')
            ->with('success', 'Cirurgia removida com sucesso.');
    }
}
