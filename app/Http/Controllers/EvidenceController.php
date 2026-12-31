<?php

namespace App\Http\Controllers;

use App\Modules\Evidence\Application\Services\EvidenceService;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use App\Support\TenantRule;
use DomainException;
use Illuminate\Http\Request;
use RuntimeException;

class EvidenceController extends Controller
{
    public function __construct(
        private readonly EvidenceService $service,
    ) {}

    public function store(Request $request)
    {
        $entityExists = match ($request->input('entity_type')) {
            'surgery'       => TenantRule::exists('surgeries', softDeletes: true),
            'custody_event' => TenantRule::exists('custody_events'),
            default         => null,
        };

        $request->validate([
            'file'          => 'required|file|max:10240',
            'entity_type'   => ['nullable', 'required_with:entity_id', 'in:surgery,custody_event'],
            'entity_id'     => array_filter(['bail', 'nullable', 'required_with:entity_type', 'integer', $entityExists]),
            'link_type'     => 'nullable|string|max:64',
            'source_system' => 'nullable|string|max:64',
        ]);

        try {
            $evidence = $this->service->storeUploadedFile(
                file: $request->file('file'),
                sourceSystem: (string) $request->input('source_system', 'manual'),
            );

            if ($request->filled('entity_type') && $request->filled('entity_id')) {
                $this->service->linkToEntity(
                    evidence: $evidence,
                    entityType: (string) $request->input('entity_type'),
                    entityId: (int) $request->input('entity_id'),
                    linkType: (string) $request->input('link_type', 'supporting_document'),
                );
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'id'     => $evidence->id,
                    'uuid'   => $evidence->uuid,
                    'sha256' => $evidence->sha256,
                ], 201);
            }

            return back()->with('success', 'Evidência armazenada com verificação SHA-256.');
        } catch (DomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            return back()->with('error', $e->getMessage());
        }
    }

    public function download(EvidenceObject $evidence)
    {
        try {
            $bytes = $this->service->retrieveAndVerify($evidence);

            return response($bytes, 200, [
                'Content-Type'           => $evidence->mime_type,
                'Content-Disposition'    => 'attachment; filename="' . basename($evidence->original_filename) . '"',
                'X-Content-Type-Options' => 'nosniff',
                'X-Evidence-SHA256'      => $evidence->sha256,
            ]);
        } catch (RuntimeException $e) {
            abort(409, $e->getMessage());
        }
    }
}
