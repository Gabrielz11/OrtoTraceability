<?php

namespace App\Modules\Evidence\Application\Services;

use App\Modules\Evidence\Domain\Models\EvidenceLink;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use App\Modules\Identity\Domain\Models\Tenant;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Private evidence management with server-side SHA-256 verification and tenant isolation (P0-07, AT-16, BR-018).
 */
class EvidenceService
{
    public const MAX_BYTES = 10 * 1024 * 1024; // 10 MB

    private const ALLOWED_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'csv', 'txt', 'json'];

    private const ALLOWED_MIMES = [
        'application/pdf',
        'image/png',
        'image/jpeg',
        'text/csv',
        'text/plain',
        'application/json',
    ];

    public function __construct(
        private readonly SecurityAuditService $securityAudit,
    ) {}

    public function storeUploadedFile(
        UploadedFile $file,
        string $sourceSystem = 'manual',
        ?EvidenceObject $supersedes = null,
        array $metadata = []
    ): EvidenceObject {
        $rawFilename = $file->getClientOriginalName();
        $this->assertSafeFilename($rawFilename);

        $ext = mb_strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new DomainException("Extensão de arquivo não permitida: '{$ext}'.");
        }

        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        if (!in_array($mime, self::ALLOWED_MIMES, true)) {
            throw new DomainException("Tipo MIME não permitido: '{$mime}'.");
        }

        $content = file_get_contents($file->getRealPath());
        if ($content === false) {
            throw new RuntimeException('Falha ao ler conteúdo do arquivo enviado.');
        }

        return $this->storeRawContent(
            content: $content,
            originalFilename: basename($rawFilename),
            extension: $ext,
            mimeType: $mime,
            sourceSystem: $sourceSystem,
            supersedes: $supersedes,
            metadata: $metadata,
        );
    }

    public function storeRawContent(
        string $content,
        string $originalFilename,
        string $extension,
        string $mimeType,
        string $sourceSystem = 'manual',
        ?EvidenceObject $supersedes = null,
        array $metadata = []
    ): EvidenceObject {
        $this->assertSafeFilename($originalFilename);

        $ext = mb_strtolower($extension);
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new DomainException("Extensão de arquivo não permitida: '{$ext}'.");
        }

        if (!in_array($mimeType, self::ALLOWED_MIMES, true)) {
            throw new DomainException("Tipo MIME não permitido: '{$mimeType}'.");
        }

        $byteSize = strlen($content);
        if ($byteSize === 0 || $byteSize > self::MAX_BYTES) {
            throw new DomainException('Tamanho do arquivo inválido ou acima do limite permitido (10 MB).');
        }

        $this->assertNotExecutablePayload($content);

        $tenantId = (auth()->hasUser() ? auth()->user()->tenant_id : null)
            ?? Tenant::ensureDefault()->id;

        if ($supersedes && (int) $supersedes->tenant_id !== (int) $tenantId) {
            throw new DomainException('Evidência anterior fora do escopo do tenant autenticado.');
        }

        $uuid       = (string) Str::uuid();
        $sha256     = hash('sha256', $content);
        $storageKey = "evidence/t{$tenantId}/{$uuid}.{$ext}";

        return DB::transaction(function () use ($tenantId, $uuid, $storageKey, $originalFilename, $mimeType, $byteSize, $sha256, $supersedes, $sourceSystem, $metadata, $content) {
            Storage::disk('local')->put($storageKey, $content);

            // Verificação imediata pós-gravação
            $storedHash = hash('sha256', (string) Storage::disk('local')->get($storageKey));
            if (!hash_equals($sha256, $storedHash)) {
                Storage::disk('local')->delete($storageKey);
                throw new RuntimeException('Falha na verificação de integridade SHA-256 após armazenamento.');
            }

            $version = 1;
            if ($supersedes) {
                $version = $supersedes->version + 1;
                $supersedes->update(['status' => 'superseded']);
            }

            $evidence = EvidenceObject::create([
                'tenant_id'         => $tenantId,
                'uuid'              => $uuid,
                'storage_disk'      => 'local',
                'storage_key'       => $storageKey,
                'original_filename' => $originalFilename,
                'mime_type'         => $mimeType,
                'byte_size'         => $byteSize,
                'sha256'            => $sha256,
                'version'           => $version,
                'supersedes_id'     => $supersedes?->id,
                'status'            => 'active',
                'source_system'     => $sourceSystem,
                'uploaded_by'       => auth()->id(),
                'metadata'          => $metadata,
            ]);

            $this->securityAudit->record(
                stream: 'evidence',
                action: 'evidence.uploaded',
                subjectType: 'evidence_object',
                subjectId: (string) $evidence->id,
                payload: [
                    'uuid'          => $uuid,
                    'sha256'        => $sha256,
                    'byte_size'     => $byteSize,
                    'mime_type'     => $mimeType,
                    'version'       => $version,
                    'source_system' => $sourceSystem,
                ],
                tenantId: $tenantId,
            );

            return $evidence;
        });
    }

    public function linkToEntity(
        EvidenceObject $evidence,
        string $entityType,
        int $entityId,
        string $linkType = 'supporting_document'
    ): EvidenceLink {
        $tenantId = (auth()->hasUser() ? auth()->user()->tenant_id : null)
            ?? (int) $evidence->tenant_id;

        if ((int) $evidence->tenant_id !== (int) $tenantId) {
            throw new DomainException('Evidência fora do escopo do tenant autenticado (BR-001).');
        }

        $link = EvidenceLink::firstOrCreate([
            'tenant_id'          => $tenantId,
            'evidence_object_id' => $evidence->id,
            'entity_type'        => $entityType,
            'entity_id'          => $entityId,
            'link_type'          => $linkType,
        ], [
            'created_by' => auth()->id(),
        ]);

        $this->securityAudit->record(
            stream: 'evidence',
            action: 'evidence.linked',
            subjectType: $entityType,
            subjectId: (string) $entityId,
            payload: [
                'evidence_id' => $evidence->id,
                'link_type'   => $linkType,
            ],
            tenantId: $tenantId,
        );

        return $link;
    }

    /**
     * Retrieves private evidence bytes after verifying tenant ownership and SHA-256 integrity (AT-16).
     */
    public function retrieveAndVerify(EvidenceObject $evidence): string
    {
        if (auth()->hasUser() && (int) auth()->user()->tenant_id !== (int) $evidence->tenant_id) {
            throw new DomainException('Acesso negado à evidência de outro tenant (BR-001).');
        }

        $disk = Storage::disk($evidence->storage_disk);
        if (!$disk->exists($evidence->storage_key)) {
            throw new RuntimeException('Objeto de evidência não encontrado no armazenamento privado.');
        }

        $content      = (string) $disk->get($evidence->storage_key);
        $actualSha256 = hash('sha256', $content);

        if (!hash_equals((string) $evidence->sha256, $actualSha256)) {
            $this->securityAudit->record(
                stream: 'evidence',
                action: 'evidence.integrity_mismatch',
                subjectType: 'evidence_object',
                subjectId: (string) $evidence->id,
                payload: [
                    'expected_sha256' => $evidence->sha256,
                    'actual_sha256'   => $actualSha256,
                ],
                tenantId: (int) $evidence->tenant_id,
            );

            throw new RuntimeException('Violação de integridade detectada: o hash SHA-256 da evidência não confere com o registrado.');
        }

        $this->securityAudit->record(
            stream: 'evidence',
            action: 'evidence.downloaded',
            subjectType: 'evidence_object',
            subjectId: (string) $evidence->id,
            payload: [
                'uuid'      => $evidence->uuid,
                'sha256'    => $evidence->sha256,
                'byte_size' => $evidence->byte_size,
            ],
            tenantId: (int) $evidence->tenant_id,
        );

        return $content;
    }

    private function assertSafeFilename(string $filename): void
    {
        if (
            $filename === ''
            || str_contains($filename, '..')
            || str_contains($filename, '/')
            || str_contains($filename, '\\')
            || str_contains($filename, "\0")
        ) {
            throw new DomainException('Nome de arquivo inválido ou tentativa de path traversal detectada.');
        }
    }

    private function assertNotExecutablePayload(string $content): void
    {
        $head = substr($content, 0, 512);
        if (
            str_contains($head, '<?php')
            || stripos($head, '<script') !== false
            || str_starts_with($head, 'MZ')
            || str_starts_with($head, '#!')
        ) {
            throw new DomainException('Conteúdo executável ou potencialmente malicioso bloqueado.');
        }
    }
}
