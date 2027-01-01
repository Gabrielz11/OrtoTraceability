<?php

namespace App\Http\Controllers;

use App\Http\Resources\ImportBatchResource;
use App\Modules\Import\Application\Services\CsvImportService;
use App\Modules\Import\Domain\Models\ImportBatch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function __construct(
        private readonly CsvImportService $importService,
    ) {}

    public function index(Request $request): View|JsonResponse
    {
        $batches = ImportBatch::with(['uploader', 'committer'])
            ->latest('id')
            ->paginate(20);

        if ($request->expectsJson()) {
            return response()->json(['batches' => $batches->through(fn (ImportBatch $batch) => (new ImportBatchResource($batch))->resolve($request))]);
        }

        return view('imports.index', compact('batches'));
    }

    public function stage(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'import_type'   => 'required|in:products,billing_observations',
            'source_system' => 'nullable|string|max:64',
            'csv_file'      => 'required|file|max:5120',
        ]);

        $file = $request->file('csv_file');
        $raw  = file_get_contents($file->getRealPath());
        if ($raw === false) {
            return $this->errorResponse($request, 'Falha ao ler arquivo enviado.', 422);
        }

        try {
            $batch = $this->importService->stageCsv(
                importType: $validated['import_type'],
                rawContent: $raw,
                originalFilename: $file->getClientOriginalName(),
                sourceSystem: $validated['source_system'] ?? 'csv_upload',
                actor: $request->user(),
            );
        } catch (DomainException $e) {
            return $this->errorResponse($request, $e->getMessage(), 422);
        }

        if ($request->expectsJson()) {
            return response()->json(['batch' => (new ImportBatchResource($batch))->resolve($request)], 201);
        }

        return redirect()
            ->route('imports.show', $batch)
            ->with('success', "Arquivo analisado em staging: {$batch->valid_rows} linha(s) válida(s), {$batch->rejected_rows} rejeitada(s).");
    }

    public function show(Request $request, ImportBatch $batch): View|JsonResponse
    {
        $batch->load(['records', 'uploader', 'committer']);

        $replacements = $this->importService->pendingReplacements($batch);

        if ($request->expectsJson()) {
            // Só aparece quando há o que conferir: quem confirma pela API devolve os current_id em `replaces`.
            return response()->json(['batch' => (new ImportBatchResource($batch))->resolve($request)]
                + ($replacements ? ['replacements' => $replacements] : []));
        }

        return view('imports.show', compact('batch', 'replacements'));
    }

    public function commit(Request $request, ImportBatch $batch): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'authorize_replacement' => 'sometimes|boolean',
            'replacement_reason'    => 'nullable|string|max:200',
            'replaces'              => 'sometimes|array|max:1000',
            'replaces.*'            => 'integer',
        ]);

        try {
            $committed = $this->importService->commitBatch(
                $batch,
                $request->user(),
                ($validated['authorize_replacement'] ?? false) ? ($validated['replacement_reason'] ?? null) : null,
                $validated['replaces'] ?? [],
            );
        } catch (DomainException $e) {
            return $this->errorResponse($request, $e->getMessage(), 422);
        }

        if ($request->expectsJson()) {
            return response()->json(['batch' => (new ImportBatchResource($committed))->resolve($request)], 200);
        }

        return redirect()
            ->route('imports.show', $committed)
            ->with('success', "Commit transacional concluído: {$committed->committed_rows} registro(s) efetivado(s).");
    }

    private function errorResponse(Request $request, string $message, int $status): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return back()->with('error', $message)->withInput();
    }
}
