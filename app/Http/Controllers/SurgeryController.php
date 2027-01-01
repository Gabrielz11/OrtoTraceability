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
use App\Modules\Stock\Domain\CatalogCodeIndex;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Application\Services\SurgeryMaterialService;
use App\Modules\Surgery\Application\Services\SurgeryService;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Domain\Models\Organization;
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

        $hospitals = $this->hospitals();

        return view('surgeries.create', compact('kitProcedures', 'hospitals'));
    }

    public function store(Request $request)
    {
        $surgery = $this->surgeryService->store($this->validateSurgery($request));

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

        $all_products = ProductTemplate::orderBy('nome')->get(['id', 'codigo', 'nome', 'fabricante', 'ativo']);
        $catalog_products = $all_products->where('ativo', true)->values();

        $surgery->load(['materials', 'kits.kitTemplate', 'authorization.items']);

        $authorizations = $surgery->authorizations()->with('items')->get();
        // Inclui os inativos: item antigo com código de catálogo continua identificado.
        $catalog_codes = new CatalogCodeIndex($all_products);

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

        $correcting = $billingObservations
            ->where('document_state', 'confirmed')
            ->firstWhere('id', (int) request()->query('corrigir'));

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
            'correcting',
            'authorizations',
            'catalog_codes',
            'all_products',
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

        $hospitals = $this->hospitals($surgery->hospital_organization_id);

        return view('surgeries.edit', compact('surgery', 'kitProcedures', 'hospitals'));
    }

    public function update(Request $request, Surgery $surgery)
    {
        $this->surgeryService->update($surgery, $this->validateSurgery($request));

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

        // Só o status: reenviar o nome do hospital poderia trocar o vínculo.
        $this->surgeryService->update($surgery, ['status' => $request->status]);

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
        // Valores decimais chegam e seguem como texto: nunca passam por float.
        $decimal = ['string', 'regex:/^\d{1,10}(\.\d{1,4})?$/'];

        $validated = $request->validate([
            'document_ref'                => 'required|string|max:100',
            'supersedes_id'               => ['nullable', TenantRule::exists('billing_observations')],
            'revision_reason'             => 'nullable|string|max:255',
            'lines'                       => 'required|array|min:1|max:100',
            'lines.*.product_template_id' => ['nullable', TenantRule::exists('product_templates')],
            'lines.*.product_ref'         => 'required_without:lines.*.product_template_id|nullable|string|max:100',
            'lines.*.business_line_key'   => 'required|string|max:100',
            'lines.*.quantity'            => ['required', ...$decimal],
            'lines.*.unit_price'          => ['nullable', ...$decimal],
            'lines.*.currency'            => 'required|string|size:3',
            'lines.*.line_type'           => 'required|in:charge,credit_reversal',
            'lines.*.uom'                 => 'sometimes|required|string|max:16',
            'lines.*.item_category'       => 'sometimes|required|in:implant_consumable,reusable_instrument,service,unknown',
        ]);

        $codes = ProductTemplate::whereIn('id', array_filter(array_column($validated['lines'], 'product_template_id')))
            ->pluck('codigo', 'id');

        $lines = array_map(function (array $line) use ($codes) {
            if (!empty($line['product_template_id'])) {
                $line['product_ref'] = $codes[$line['product_template_id']];
            }
            $line['currency'] = strtoupper($line['currency']);

            return $line;
        }, array_values($validated['lines']));

        $back = redirect()->route('surgeries.show', ['surgery' => $surgery, 'tab' => 'evidence']);

        try {
            $observation = $this->billingService->recordRevision(
                $surgery,
                $validated['document_ref'],
                $lines,
                sourceSystem: 'surgery_ui',
                supersedes: isset($validated['supersedes_id']) ? BillingObservation::find($validated['supersedes_id']) : null,
                revisionReason: $validated['revision_reason'] ?? null,
            );
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return $back->with('success', $observation->wasRecentlyCreated
            ? 'Observação de cobrança registrada com precisão decimal.'
            : 'Esta cobrança já estava registrada; nada foi duplicado.');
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

    private function validateSurgery(Request $request): array
    {
        return $request->validate([
            'data_hora'                => 'required|date',
            'procedimento'             => 'nullable|string|max:255',
            'hospital_organization_id' => ['nullable', TenantRule::exists('organizations')->where('kind', 'hospital')],
            'hospital'            => 'required_without:hospital_organization_id|prohibits:hospital_organization_id|nullable|string|max:255',
            'plano_saude'              => 'nullable|string|max:255',
            'medico'                   => 'required|string|max:255',
            'paciente'                 => 'required|string|max:255',
            'status'                   => 'required|in:agendada,realizada,cancelada',
            'observacoes'              => 'nullable|string',
        ], [
            'hospital.required_without' => __('Escolha um hospital da lista ou informe o nome de um novo.'),
            'hospital.prohibits'        => __('Escolha um hospital da lista ou informe um novo, não os dois.'),
        ]);
    }

    /** Hospitais ativos do tenant e o já ligado à cirurgia, mesmo que inativo. */
    private function hospitals(?int $current = null)
    {
        return Organization::where('kind', 'hospital')
            ->where(fn ($query) => $query->where('active', true)->orWhere('id', $current ?? 0))
            ->orderBy('name')
            ->get(['id', 'name']);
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
