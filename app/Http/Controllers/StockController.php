<?php

namespace App\Http\Controllers;

use App\Modules\Stock\Application\Services\StockBalanceQuery;
use App\Modules\Stock\Application\Services\StockReceiptService;
use App\Modules\Stock\Domain\Exceptions\StockReceiptRefused;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Traceability\Domain\Exceptions\IdempotencyConflictException;
use App\Support\TenantRule;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StockController extends Controller
{
    public function __construct(
        private readonly StockBalanceQuery $balances,
    ) {}

    // ─── TELA PRINCIPAL ────────────────────────────────────────────────────────

    public function index()
    {
        $products = ProductTemplate::where('ativo', true)
            ->when(request('search'), fn ($q) =>
                $q->where('nome', 'like', '%' . request('search') . '%')
                  ->orWhere('fabricante', 'like', '%' . request('search') . '%')
                  ->orWhere('codigo', 'like', '%' . request('search') . '%')
            )
            ->when(request('tipo'), fn ($q) => $q->where('tipo', request('tipo')))
            ->when(request('categoria'), fn ($q) => $q->where('categoria', request('categoria')))
            ->orderBy('fabricante')
            ->orderBy('nome')
            ->paginate(20)
            ->withQueryString();

        $balances = $this->balances->byProduct($products->modelKeys());

        $alerts = [
            'sem_estoque' => ProductTemplate::where('ativo', true)->whereNotIn('id', $this->balances->productsInStock())->count(),
            'near_expiry' => $this->balances->expiringLots()->count(),
            'vencidos'    => $this->balances->expiredLots()->count(),
        ];

        $tipos = [
            'implante_esteril' => 'Implante',
            'instrumental'     => 'Instrumental',
            'consumivel'       => 'Consumível',
        ];

        $categorias = [
            'protese_quadril'    => 'Prótese Quadril',
            'protese_joelho'     => 'Prótese Joelho',
            'protese_ombro'      => 'Prótese Ombro',
            'coluna'             => 'Coluna',
            'trauma'             => 'Trauma',
            'instrumental_geral' => 'Instrumental Geral',
            'consumivel_geral'   => 'Consumível Geral',
        ];

        return view('stock.index', compact('products', 'balances', 'alerts', 'tipos', 'categorias'));
    }

    // ─── PRODUTO (CATÁLOGO) ────────────────────────────────────────────────────

    public function createProduct()
    {
        return view('stock.products.create');
    }

    public function storeProduct(Request $request)
    {
        $validated = $request->validate([
            'codigo'              => ['required', 'string', 'max:100', TenantRule::unique('product_templates', 'codigo')],
            'nome'                => 'required|string|max:255',
            'fabricante'          => 'required|string|max:255',
            'tipo'                => 'required|in:implante_esteril,instrumental,consumivel',
            'categoria'           => 'required|in:protese_quadril,protese_joelho,protese_ombro,coluna,trauma,instrumental_geral,consumivel_geral',
            'codigo_anvisa'       => 'nullable|string|max:100',
            'unidade_medida'      => 'nullable|string|max:50',
            'requer_numero_serie' => 'boolean',
            'requer_lote'         => 'boolean',
            'observacoes'         => 'nullable|string',
        ]);

        $validated['requer_numero_serie'] = $request->boolean('requer_numero_serie');
        $validated['requer_lote']         = $request->boolean('requer_lote', true);

        ProductTemplate::create($validated);

        return redirect()
            ->route('stock.index')
            ->with('success', "Produto \"{$validated['nome']}\" cadastrado no catálogo.");
    }

    public function editProduct(ProductTemplate $product)
    {
        return view('stock.products.edit', compact('product'));
    }

    public function updateProduct(Request $request, ProductTemplate $product)
    {
        $validated = $request->validate([
            'codigo'              => ['required', 'string', 'max:100', TenantRule::unique('product_templates', 'codigo')->ignore($product->id)],
            'nome'                => 'required|string|max:255',
            'fabricante'          => 'required|string|max:255',
            'tipo'                => 'required|in:implante_esteril,instrumental,consumivel',
            'categoria'           => 'required|in:protese_quadril,protese_joelho,protese_ombro,coluna,trauma,instrumental_geral,consumivel_geral',
            'codigo_anvisa'       => 'nullable|string|max:100',
            'unidade_medida'      => 'nullable|string|max:50',
            'requer_numero_serie' => 'boolean',
            'requer_lote'         => 'boolean',
            'observacoes'         => 'nullable|string',
        ]);

        $validated['requer_numero_serie'] = $request->boolean('requer_numero_serie');
        $validated['requer_lote']         = $request->boolean('requer_lote', true);

        $product->update($validated);

        return redirect()
            ->route('stock.index')
            ->with('success', "Produto \"{$product->nome}\" atualizado.");
    }

    // ─── ENTRADAS DE ESTOQUE ──────────────────────────────────────────────────

    public function createItem(ProductTemplate $product)
    {
        return view('stock.items.create', [
            'product'        => $product,
            'lotRequired'    => $product->requer_lote || $product->requer_numero_serie,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function storeItem(Request $request, ProductTemplate $product, StockReceiptService $receipts)
    {
        $validated = $request->validate([
            'lote'            => [$product->requer_lote ? 'required' : 'nullable', 'required_with:numero_serie', 'string', 'max:100'],
            'numero_serie'    => [$product->requer_numero_serie ? 'required' : 'nullable', 'string', 'max:100'],
            'validade'        => 'nullable|date',
            'tamanho'         => 'nullable|string|max:50',
            'quantidade'      => 'required|integer|min:1|max:9999',
            'idempotency_key' => 'nullable|uuid',
        ]);

        try {
            $receipts->receive($product, $validated, $validated['idempotency_key'] ?? null);
        } catch (IdempotencyConflictException) {
            // Formulário já enviado e reaberto pelo navegador: volta preenchido, com uma chave nova.
            return redirect()->route('stock.items.create', $product)
                ->withInput($request->except('idempotency_key'))
                ->with('error', __('Este formulário já foi usado em outra entrada. Confira os dados e envie de novo.'));
        } catch (StockReceiptRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('stock.index')
            ->with('success', "Entrada registrada: {$product->nome}" .
                (!empty($validated['lote']) ? " · Lote {$validated['lote']}" : '') . '.');
    }

    // ─── SHOW (detalhe do produto com os saldos por lote e série) ──────────────────────────

    public function showProduct(ProductTemplate $product)
    {
        $rows = $this->balances->byProduct([$product->id])->get($product->id, collect());

        return view('stock.products.show', compact('product', 'rows'));
    }
}
