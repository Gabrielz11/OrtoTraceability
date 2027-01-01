<?php

namespace App\Http\Controllers;

use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Authorization\Domain\Models\Authorization;
use App\Modules\Authorization\Domain\Models\AuthorizationItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Support\TenantRule;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AuthorizationController extends Controller
{
    private const COMPLETENESS_RULE = 'required|in:complete,incomplete,unknown,not_applicable';

    // Toda data e hora de formulário chega com o fuso do navegador; sem ele não há como saber o instante.
    private const EFFECTIVE_AT_RULE = ['nullable', 'date', 'regex:/T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/'];

    private const EFFECTIVE_AT_MESSAGE = ['effective_at.regex' => 'Informe a vigência com o fuso horário.'];

    public function __construct(
        private readonly AuthorizationService $service,
    ) {}

    public function create(Surgery $surgery)
    {
        return view('authorizations.create', compact('surgery'));
    }

    public function store(Request $request, Surgery $surgery): RedirectResponse|JsonResponse
    {
        $validated = $request->validate($this->documentRules());

        return $this->attempt($request, function () use ($surgery, $validated) {
            $this->service->store($surgery, $validated);

            return redirect()->route('surgeries.show', $surgery)->with('success', 'Autorização cadastrada.');
        });
    }

    public function update(Request $request, Authorization $authorization): RedirectResponse|JsonResponse
    {
        $validated = $request->validate($this->documentRules());

        return $this->attempt($request, function () use ($authorization, $validated) {
            $this->service->update($authorization, $validated);

            return redirect()->route('surgeries.show', $authorization->surgery_id)->with('success', 'Autorização atualizada.');
        });
    }

    public function addItem(Request $request, Authorization $authorization): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'product_template_id'   => ['nullable', TenantRule::exists('product_templates')],
            'codigo_produto'        => 'nullable|string|max:255',
            'descricao_produto'     => 'required_without:product_template_id|nullable|string|max:255',
            'quantidade_autorizada' => 'required|integer|min:1',
            'valor_unitario'        => 'nullable|numeric',
            'coberto'               => 'boolean',
        ]);

        return $this->attempt($request, function () use ($authorization, $validated) {
            $this->service->addItem($authorization, $validated);

            return $this->toAuthorizationTab($authorization, 'Item adicionado à autorização.');
        });
    }

    public function removeItem(Request $request, Authorization $authorization, AuthorizationItem $item): RedirectResponse|JsonResponse
    {
        return $this->attempt($request, function () use ($authorization, $item) {
            $this->service->removeItem($item);

            return $this->toAuthorizationTab($authorization, 'Item removido.');
        });
    }

    public function discard(Request $request, Authorization $authorization): RedirectResponse|JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:1000']);

        return $this->attempt($request, function () use ($authorization, $validated) {
            $this->service->discard($authorization, $validated['reason']);

            return $this->toAuthorizationTab($authorization, 'Rascunho descartado.');
        });
    }

    public function confirm(Request $request, Authorization $authorization): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'completeness_status' => self::COMPLETENESS_RULE,
            'effective_at'        => self::EFFECTIVE_AT_RULE,
            'revision_reason'     => 'nullable|string|max:1000',
        ], self::EFFECTIVE_AT_MESSAGE);

        return $this->attempt($request, function () use ($authorization, $validated) {
            $this->service->confirm(
                authorization: $authorization,
                completenessStatus: $validated['completeness_status'],
                effectiveAt: $this->effectiveAt($validated),
                reason: $validated['revision_reason'] ?? null,
            );

            return $this->toAuthorizationTab($authorization, 'Autorização confirmada.');
        });
    }

    public function revise(Request $request, Authorization $authorization): RedirectResponse|JsonResponse
    {
        $document = [
            // Campo omitido mantém o valor da vigente; enviado vazio é erro.
            'plano_saude'          => 'sometimes|required|string|max:255',
            'codigo_autorizacao'   => 'nullable|string|max:255',
            'data_autorizacao'     => 'nullable|date',
            'validade_autorizacao' => 'nullable|date',
            'status'               => 'sometimes|required|in:nao_recebida,recebida,parcial,vencida',
            'observacoes'          => 'nullable|string',
        ];

        $validated = $request->validate($document + [
            'revision_reason'               => 'required|string|max:1000',
            'completeness_status'           => self::COMPLETENESS_RULE,
            'effective_at'                  => self::EFFECTIVE_AT_RULE,
            'items'                         => 'required_unless:completeness_status,not_applicable|array',
            'items.*.product_template_id'   => ['nullable', TenantRule::exists('product_templates')],
            'items.*.codigo_produto'        => 'nullable|string|max:255',
            'items.*.descricao_produto'     => 'required_without:items.*.product_template_id|nullable|string|max:255',
            'items.*.quantidade_autorizada' => 'required|integer|min:1',
            'items.*.uom'                   => 'sometimes|required|string|max:16',
            'items.*.valor_unitario'        => 'nullable|numeric',
            'items.*.coberto'               => 'boolean',
        ], self::EFFECTIVE_AT_MESSAGE);

        return $this->attempt($request, function () use ($authorization, $validated, $document) {
            $this->service->createRevision(
                previous: $authorization,
                data: array_intersect_key($validated, $document),
                items: $validated['items'] ?? [],
                reason: $validated['revision_reason'],
                completenessStatus: $validated['completeness_status'],
                effectiveAt: $this->effectiveAt($validated),
            );

            return $this->toAuthorizationTab($authorization, 'Nova revisão da autorização confirmada.');
        });
    }

    private function documentRules(): array
    {
        return [
            'plano_saude'          => 'required|string|max:255',
            'codigo_autorizacao'   => 'nullable|string|max:255',
            'data_autorizacao'     => 'nullable|date',
            'validade_autorizacao' => 'nullable|date',
            'status'               => 'required|in:nao_recebida,recebida,parcial,vencida',
            'observacoes'          => 'nullable|string',
        ];
    }

    private function effectiveAt(array $validated): ?Carbon
    {
        return isset($validated['effective_at']) ? Carbon::parse($validated['effective_at'])->utc() : null;
    }

    private function toAuthorizationTab(Authorization $authorization, string $message): RedirectResponse
    {
        return redirect()
            ->route('surgeries.show', ['surgery' => $authorization->surgery_id, 'tab' => 'authorization'])
            ->with('success', $message);
    }

    /** Recusa de regra de negócio vira mensagem na tela, ou 422 em JSON. */
    private function attempt(Request $request, Closure $action): RedirectResponse|JsonResponse
    {
        try {
            return $action();
        } catch (DomainException $e) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->withInput()->with('error', $e->getMessage());
        }
    }
}
