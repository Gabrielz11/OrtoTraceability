<?php

use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthorizationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DisplayController;
use App\Http\Controllers\DivergenceController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\FindingController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\KitTemplateController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SurgeryController;
use App\Http\Controllers\SurgeryKitController;
use App\Http\Controllers\TraceabilityExplorerController;
use Illuminate\Support\Facades\Route;

// ── Preferência de Idioma (PT/EN — público e autenticado) ──────
Route::post('/preferences/locale', function (\Illuminate\Http\Request $request) {
    $locale = (string) $request->input('locale', 'pt_BR');
    if (!in_array($locale, \App\Http\Middleware\SetLocale::SUPPORTED_LOCALES, true)) {
        $locale = 'pt_BR';
    }
    $request->session()->put('locale', $locale);
    return back();
})->name('preferences.locale');

// ── Dashboard (todos os autenticados) ──────────────────────────
Route::middleware('auth')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    // ── Evidence (privado, autorizado por tenant + SHA-256) ─────
    Route::post('/evidence', [EvidenceController::class, 'store'])->name('evidence.store');
    Route::get('/evidence/{evidence}/download', [EvidenceController::class, 'download'])->name('evidence.download');

    // ── Traceability Explorer (busca direta e reversa por lote/série — P0-11) ──
    Route::get('/traceability/explorer', [TraceabilityExplorerController::class, 'index'])->name('traceability.explorer');
});

// ── Admin + Instrumentador ──────────────────────────────────────
Route::middleware(['auth', 'role:admin,instrumentator'])->group(function () {
    Route::resource('materials', MaterialController::class);
    Route::post('materials/{material}/status', [MaterialController::class, 'changeStatus'])->name('materials.change_status');

    Route::resource('surgeries', SurgeryController::class)->except(['index', 'show']);
    Route::post('surgeries/{surgery}/status', [SurgeryController::class, 'changeStatus'])->name('surgeries.change_status');
    Route::post('surgeries/{surgery}/link', [SurgeryController::class, 'linkMaterial'])->name('surgeries.link');
    Route::post('surgeries/{surgery}/link-stock', [SurgeryController::class, 'linkStockItem'])->name('surgeries.link_stock');
    Route::delete('surgeries/{surgery}/unlink/{material}', [SurgeryController::class, 'unlinkMaterial'])->name('surgeries.unlink');
    Route::post('surgeries/{surgery}/use/{material}', [SurgeryController::class, 'markAsUsed'])->name('surgeries.use');
    Route::get('surgeries/{surgery}/display-url', [DisplayController::class, 'generateUrl'])->name('surgeries.display_url');

    // ── Stock ────────────────────────────────────────────────────
    Route::get('stock', [StockController::class, 'index'])->name('stock.index');

    Route::get('stock/products/create', [StockController::class, 'createProduct'])->name('stock.products.create');
    Route::post('stock/products', [StockController::class, 'storeProduct'])->name('stock.products.store');
    Route::get('stock/products/{product}', [StockController::class, 'showProduct'])->name('stock.products.show');
    Route::get('stock/products/{product}/edit', [StockController::class, 'editProduct'])->name('stock.products.edit');
    Route::put('stock/products/{product}', [StockController::class, 'updateProduct'])->name('stock.products.update');

    Route::get('stock/products/{product}/items/create', [StockController::class, 'createItem'])->name('stock.items.create');
    Route::post('stock/products/{product}/items', [StockController::class, 'storeItem'])->name('stock.items.store');

    // ── Kit Templates ────────────────────────────────────────────
    Route::resource('kit-templates', KitTemplateController::class);
    Route::post('kit-templates/{kitTemplate}/items', [KitTemplateController::class, 'addItem'])->name('kit-templates.add-item');
    Route::delete('kit-templates/{kitTemplate}/items/{item}', [KitTemplateController::class, 'removeItem'])->name('kit-templates.remove-item')->scopeBindings();

    // ── Surgery Kits ─────────────────────────────────────────────
    Route::get('surgeries/{surgery}/kits/create', [SurgeryKitController::class, 'create'])->name('surgery-kits.create');
    Route::post('surgeries/{surgery}/kits', [SurgeryKitController::class, 'store'])->name('surgery-kits.store');
    Route::get('surgery-kits/{surgeryKit}', [SurgeryKitController::class, 'show'])->name('surgery-kits.show');
    Route::get('surgery-kits/{surgeryKit}/resultado', [SurgeryKitController::class, 'resultado'])->name('surgery-kits.resultado');
    Route::post('surgery-kits/{surgeryKit}/resultado', [SurgeryKitController::class, 'registrarResultados'])->name('surgery-kits.registrar-resultados');
    Route::post('surgery-kits/{surgeryKit}/conferir', [SurgeryKitController::class, 'conferir'])->name('surgery-kits.conferir');
    Route::post('surgery-kits/{surgeryKit}/despachar', [SurgeryKitController::class, 'despachar'])->name('surgery-kits.despachar');
    Route::post('surgery-kits/{surgeryKit}/receber', [SurgeryKitController::class, 'confirmarRecebimento'])->name('surgery-kits.receber');
    Route::post('surgery-kits/{surgeryKit}/devolver', [SurgeryKitController::class, 'devolver'])->name('surgery-kits.devolver');
    Route::post('surgery-kits/{surgeryKit}/items/{item}/vincular', [SurgeryKitController::class, 'vincularItem'])->name('surgery-kits.vincular-item')->scopeBindings();
    Route::delete('surgery-kits/{surgeryKit}/items/{item}', [SurgeryKitController::class, 'desvincularItem'])->name('surgery-kits.desvincular-item')->scopeBindings();

    // ── Authorizations ───────────────────────────────────────────
    Route::get('surgeries/{surgery}/authorization/create', [AuthorizationController::class, 'create'])->name('authorizations.create');
    Route::post('surgeries/{surgery}/authorization', [AuthorizationController::class, 'store'])->name('authorizations.store');
    Route::put('authorizations/{authorization}', [AuthorizationController::class, 'update'])->name('authorizations.update');
    Route::post('authorizations/{authorization}/items', [AuthorizationController::class, 'addItem'])->name('authorizations.add-item');
    Route::delete('authorizations/{authorization}/items/{item}', [AuthorizationController::class, 'removeItem'])->name('authorizations.remove-item')->scopeBindings();
    Route::post('authorizations/{authorization}/discard', [AuthorizationController::class, 'discard'])->name('authorizations.discard');
    // Com guia vigente, confirmar também a substitui: o serviço só permite ao admin.
    Route::post('authorizations/{authorization}/confirm', [AuthorizationController::class, 'confirm'])->name('authorizations.confirm');
    Route::post('authorizations/{authorization}/revise', [AuthorizationController::class, 'revise'])->name('authorizations.revise')->middleware('role:admin');
});

// ── Visualização de Cirurgia + Evidências (Admin + Instrumentador + Auditor) ──
Route::middleware(['auth', 'role:admin,instrumentator,auditor'])->group(function () {
    Route::get('surgeries', [SurgeryController::class, 'index'])->name('surgeries.index');
    Route::get('surgeries/{surgery}', [SurgeryController::class, 'show'])->name('surgeries.show');
    Route::post('surgeries/{surgery}/evidence', [SurgeryController::class, 'attachEvidence'])->name('surgeries.evidence.store');
});

// ── Admin + Auditor ─────────────────────────────────────────────
Route::middleware(['auth', 'role:admin,auditor'])->group(function () {
    Route::post('surgeries/{surgery}/billing', [SurgeryController::class, 'recordBilling'])->name('surgeries.billing.store');
    Route::post('surgeries/{surgery}/audit-run', [SurgeryController::class, 'runAudit'])->name('surgeries.audit.run');
    Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
    Route::get('divergences', [DivergenceController::class, 'index'])->name('divergences.index');
    Route::patch('divergences/{divergence}/acknowledge', [DivergenceController::class, 'acknowledge'])->name('divergences.acknowledge');

    // ── Centro de Achados e Revisão Humana (P0-10) ──────────────
    Route::get('findings', [FindingController::class, 'index'])->name('findings.index');
    Route::get('findings/{finding}', [FindingController::class, 'show'])->name('findings.show');
    Route::post('findings/{finding}/investigate', [FindingController::class, 'investigate'])->name('findings.investigate');
    Route::post('findings/{finding}/resolutions', [FindingController::class, 'proposeResolution'])->name('findings.resolutions.store');
    Route::post('findings/resolutions/{resolution}/review', [FindingController::class, 'reviewResolution'])->name('findings.resolutions.review');

    // ── Importação CSV em Staging (P0-12) ───────────────────────
    Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
    Route::post('imports/stage', [ImportController::class, 'stage'])->name('imports.stage');
    Route::get('imports/{batch}', [ImportController::class, 'show'])->name('imports.show');
    Route::post('imports/{batch}/commit', [ImportController::class, 'commit'])->name('imports.commit');

    // ── Exportação CSV Segura (P0-13) ───────────────────────────
    Route::get('reports/export/findings.csv', [ReportExportController::class, 'exportFindings'])->name('reports.export.findings');
    Route::get('reports/export/balances.csv', [ReportExportController::class, 'exportBalances'])->name('reports.export.balances');
});

// ── Display (TV/Kiosk) — público com URL assinada ───────────────
Route::get('/display/surgery/{surgery}', [DisplayController::class, 'show'])
    ->name('display.surgery')
    ->middleware('signed');

Route::get('/api/surgeries/{surgery}/materials-status', [DisplayController::class, 'materialsStatus'])
    ->middleware('auth');

require __DIR__ . '/auth.php';
