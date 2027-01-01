<?php

namespace App\Modules\Import\Application\Services;

use App\Models\User;
use App\Modules\Billing\Application\Services\BillingObservationService;
use App\Modules\Billing\Domain\Exceptions\UnauthorizedReplacement;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Import\Domain\Models\ImportBatch;
use App\Modules\Import\Domain\Models\SourceRecord;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staged CSV import pipeline with security validation, row-level preview,
 * and atomic idempotent commit (P0-12, BR-021, AT-27, AT-28).
 */
class CsvImportService
{
    public const ALLOWED_TYPES = ['products', 'billing_observations'];

    private const PRODUCT_TIPOS = ['implante_esteril', 'instrumental', 'consumivel'];

    private const PRODUCT_CATEGORIAS = [
        'protese_quadril',
        'protese_joelho',
        'protese_ombro',
        'coluna',
        'trauma',
        'instrumental_geral',
        'consumivel_geral',
    ];

    private const REQUIRED_HEADERS = [
        'products'             => ['codigo', 'nome', 'fabricante', 'tipo', 'categoria'],
        'billing_observations' => ['surgery_id', 'document_ref', 'business_line_key', 'product_code', 'quantity', 'currency'],
    ];

    private const OPTIONAL_HEADERS = [
        'products'             => ['requer_lote', 'requer_numero_serie'],
        'billing_observations' => ['unit_price', 'line_type'],
    ];

    public function __construct(
        private readonly CsvSecurityValidator $validator,
        private readonly BillingObservationService $billingService,
        private readonly SecurityAuditService $securityAudit,
    ) {}

    public function stageCsv(
        string $importType,
        string $rawContent,
        string $originalFilename,
        string $sourceSystem = 'csv_upload',
        ?User $actor = null
    ): ImportBatch {
        if (!in_array($importType, self::ALLOWED_TYPES, true)) {
            throw new DomainException("Tipo de importação CSV não suportado: '{$importType}'.");
        }

        $this->validator->assertSafeFile($rawContent, $originalFilename);

        $tenantId = (int) (($actor?->tenant_id ?? (auth()->hasUser() ? auth()->user()->tenant_id : null))
            ?? Tenant::ensureDefault()->id);

        // Remove UTF-8 BOM se presente
        $cleanContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent) ?? $rawContent;
        $fileSha256   = hash('sha256', $cleanContent);

        // Idempotência por arquivo (tenant_id + import_type + file_sha256)
        $batchKey = ['tenant_id' => $tenantId, 'import_type' => $importType, 'file_sha256' => $fileSha256];
        $existing = ImportBatch::withoutGlobalScope('tenant')->where($batchKey)->first();

        if ($existing?->status === 'committed') {
            return $existing->load('records');
        }

        $parsed = $this->parseCsvRows($cleanContent);
        if (empty($parsed['headers'])) {
            throw new DomainException('Arquivo CSV sem cabeçalho válido.');
        }

        $missingHeaders = array_values(array_diff(self::REQUIRED_HEADERS[$importType], $parsed['headers']));
        if (!empty($missingHeaders)) {
            throw new DomainException('Cabeçalhos obrigatórios ausentes no CSV: ' . implode(', ', $missingHeaders) . '.');
        }

        // Recusa antes de gravar: uma coluna inesperada pode trazer dado de paciente para raw_payload.
        $unknownHeaders = array_diff(array_filter($parsed['headers'], fn ($h) => $h !== ''), self::REQUIRED_HEADERS[$importType], self::OPTIONAL_HEADERS[$importType]);
        if (!empty($unknownHeaders)) {
            throw new DomainException('Colunas não reconhecidas no CSV: ' . Str::limit(implode(', ', $unknownHeaders), 300) . '. Remova-as e envie de novo; nada foi guardado.');
        }

        if (count($parsed['rows']) > CsvSecurityValidator::MAX_ROWS) {
            throw new DomainException('Quantidade de linhas excede o limite máximo permitido (' . CsvSecurityValidator::MAX_ROWS . ').');
        }

        return DB::transaction(function () use ($tenantId, $importType, $sourceSystem, $originalFilename, $fileSha256, $batchKey, $parsed, $actor) {
            // Arquivo idêntico a um lote não confirmado: as linhas são validadas de novo, no mesmo lote.
            // createOrFirst cobre dois envios simultâneos; o lock impede a confirmação no meio da validação.
            $batch = ImportBatch::withoutGlobalScope('tenant')->createOrFirst($batchKey, [
                'source_system'     => substr(trim($sourceSystem), 0, 64) ?: 'csv_upload',
                'original_filename' => basename($originalFilename),
                'status'            => 'staged',
                'total_rows'        => count($parsed['rows']),
                'valid_rows'        => 0,
                'rejected_rows'     => 0,
                'committed_rows'    => 0,
                'uploaded_by'       => $actor?->id ?? auth()->id(),
            ]);

            $batch = ImportBatch::withoutGlobalScope('tenant')->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status === 'committed') {
                return $batch->load('records');
            }

            $validCount    = 0;
            $rejectedCount = 0;

            foreach ($parsed['rows'] as $index => $rawRow) {
                $rowNumber = $index + 2; // linha 1 é cabeçalho
                $validation = $importType === 'products'
                    ? $this->validateProductRow($rawRow)
                    : $this->validateBillingRow($rawRow, $tenantId);

                $isValid = empty($validation['errors']);
                if ($isValid) {
                    $validCount++;
                } else {
                    $rejectedCount++;
                }

                SourceRecord::withoutGlobalScope('tenant')->updateOrCreate(['import_batch_id' => $batch->id, 'row_number' => $rowNumber], [
                    'tenant_id'          => $tenantId,
                    'raw_payload'        => $rawRow,
                    'normalized_payload' => $isValid ? $validation['normalized'] : null,
                    'row_hash'           => hash('sha256', json_encode($rawRow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                    'status'             => $isValid ? 'valid' : 'rejected',
                    'error_messages'     => $isValid ? null : $validation['errors'],
                ]);
            }

            $batch->update([
                'valid_rows'    => $validCount,
                'rejected_rows' => $rejectedCount,
            ]);

            $this->securityAudit->record(
                stream: 'csv_import',
                action: 'import.staged',
                subjectType: 'import_batch',
                subjectId: (string) $batch->id,
                payload: [
                    'import_type'   => $importType,
                    'file_sha256'   => $fileSha256,
                    'total_rows'    => $batch->total_rows,
                    'valid_rows'    => $validCount,
                    'rejected_rows' => $rejectedCount,
                ],
                tenantId: $tenantId,
            );

            return $batch->fresh('records');
        });
    }

    /**
     * Documentos de um lote ainda não efetivado que substituiriam uma fatura vigente.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingReplacements(ImportBatch $batch): array
    {
        if ($batch->status !== 'staged' || $batch->import_type !== 'billing_observations') {
            return [];
        }

        $records = SourceRecord::where('import_batch_id', $batch->id)->where('status', 'valid')->orderBy('row_number')->get();
        $replacements = [];

        foreach ($this->billingDocuments($records) as $group) {
            $first = $group->first()->normalized_payload;
            $surgery = Surgery::find($first['surgery_id']);

            if ($surgery && $found = $this->billingService->pendingReplacement($surgery, $first['document_ref'], $this->billingLines($group))) {
                $replacements[] = ['surgery_id' => $surgery->id, 'document_ref' => $first['document_ref']] + $found;
            }
        }

        return $replacements;
    }

    /**
     * Linhas válidas por (surgery_id, document_ref), em ordem de cirurgia: a mesma em que são travadas,
     * para duas importações não se bloquearem mutuamente.
     */
    private function billingDocuments(Collection $records): Collection
    {
        return $records
            ->groupBy(fn ($r) => $r->normalized_payload['surgery_id'] . '|' . $r->normalized_payload['document_ref'])
            ->sortBy(fn ($group) => (int) $group->first()->normalized_payload['surgery_id']);
    }

    private function billingLines(Collection $records): array
    {
        return $records->map(function ($record) {
            $n = $record->normalized_payload;

            return [
                'product_template_id' => $n['product_template_id'],
                'product_ref'         => $n['product_code'],
                'business_line_key'   => $n['business_line_key'],
                'quantity'            => $n['quantity'],
                'uom'                 => 'EA',
                'unit_price'          => $n['unit_price'],
                'currency'            => $n['currency'],
                'line_type'           => $n['line_type'],
            ];
        })->values()->all();
    }

    /**
     * @param ?string $replacementReason motivo informado ao autorizar substituições; sem ele nenhuma é feita
     * @param array<int,int> $replaceable ids das revisões vigentes mostradas na conferência
     */
    public function commitBatch(ImportBatch $batch, User $actor, ?string $replacementReason = null, array $replaceable = []): ImportBatch
    {
        $replacementReason = trim((string) $replacementReason);
        $replaceable = $replacementReason === '' ? [] : array_map('intval', $replaceable);

        if ((int) $batch->tenant_id !== (int) $actor->tenant_id) {
            throw new DomainException('Lote de importação fora do escopo do tenant autenticado.');
        }

        if (!in_array($actor->role, ['admin', 'auditor'], true)) {
            throw new DomainException('Perfil sem permissão para confirmar lotes de importação.');
        }

        if ($batch->status === 'committed') {
            return $batch->load('records');
        }

        return DB::transaction(function () use ($batch, $actor, $replacementReason, $replaceable) {
            /** @var ImportBatch $locked */
            $locked = ImportBatch::withoutGlobalScope('tenant')
                ->whereKey($batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'committed') {
                return $locked->load('records');
            }

            $validRecords = SourceRecord::withoutGlobalScope('tenant')
                ->where('import_batch_id', $locked->id)
                ->where('status', 'valid')
                ->orderBy('row_number')
                ->get();

            if ($validRecords->isEmpty()) {
                throw new DomainException('Nenhuma linha válida disponível para commit neste lote.');
            }

            $committedCount = 0;

            if ($locked->import_type === 'products') {
                foreach ($validRecords as $record) {
                    $data = $record->normalized_payload;

                    $product = ProductTemplate::withoutGlobalScope('tenant')
                        ->where('tenant_id', $locked->tenant_id)
                        ->where('codigo', $data['codigo'])
                        ->first();

                    if (!$product) {
                        $product = ProductTemplate::create([
                            'tenant_id'           => $locked->tenant_id,
                            'codigo'              => $data['codigo'],
                            'nome'                => $data['nome'],
                            'fabricante'          => $data['fabricante'],
                            'tipo'                => $data['tipo'],
                            'categoria'           => $data['categoria'],
                            'requer_lote'         => $data['requer_lote'],
                            'requer_numero_serie' => $data['requer_numero_serie'],
                        ]);
                    } else {
                        $product->update([
                            'nome'                => $data['nome'],
                            'fabricante'          => $data['fabricante'],
                            'tipo'                => $data['tipo'],
                            'categoria'           => $data['categoria'],
                            'requer_lote'         => $data['requer_lote'],
                            'requer_numero_serie' => $data['requer_numero_serie'],
                        ]);
                    }

                    $record->update([
                        'status'             => 'committed',
                        'target_entity_type' => 'product_template',
                        'target_entity_id'   => $product->id,
                    ]);
                    $committedCount++;
                }
            } elseif ($locked->import_type === 'billing_observations') {
                foreach ($this->billingDocuments($validRecords) as $groupRecords) {
                    $first   = $groupRecords->first()->normalized_payload;
                    $surgery = Surgery::withoutGlobalScope('tenant')
                        ->where('tenant_id', $locked->tenant_id)
                        ->whereKey($first['surgery_id'])
                        ->firstOrFail();

                    try {
                        $observation = $this->billingService->recordRevision(
                            $surgery,
                            $first['document_ref'],
                            $this->billingLines($groupRecords),
                            sourceSystem: $locked->source_system,
                            // Só vale quando o documento já existe e o conteúdo mudou.
                            revisionReason: "Importação CSV, lote #{$locked->id}: {$replacementReason}",
                            replaceable: $replaceable,
                        );
                    } catch (UnauthorizedReplacement $e) {
                        throw new DomainException($e->getMessage() . ($replacementReason === ''
                            ? ' Nada foi gravado: confira as substituições, marque a autorização e informe o motivo.'
                            : ' Essa substituição não foi mostrada e nada foi gravado: confira o lote de novo.'));
                    }

                    foreach ($groupRecords as $rec) {
                        $rec->update([
                            'status'             => 'committed',
                            'target_entity_type' => 'billing_observation',
                            'target_entity_id'   => $observation->id,
                        ]);
                        $committedCount++;
                    }
                }
            }

            $locked->update([
                'status'         => 'committed',
                'committed_rows' => $committedCount,
                'committed_by'   => $actor->id,
                'committed_at'   => now()->utc(),
            ]);

            $this->securityAudit->record(
                stream: 'csv_import',
                action: 'import.committed',
                subjectType: 'import_batch',
                subjectId: (string) $locked->id,
                payload: [
                    'import_type'    => $locked->import_type,
                    'file_sha256'    => $locked->file_sha256,
                    'committed_rows' => $committedCount,
                    'rejected_rows'  => $locked->rejected_rows,
                ],
                tenantId: (int) $locked->tenant_id,
            );

            return $locked->fresh('records');
        }, 3);
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<string, string>>}
     */
    private function parseCsvRows(string $content): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            return ['headers' => [], 'rows' => []];
        }

        // Detecta separador ',' ou ';' na linha de cabeçalho
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        rewind($handle);

        $rawHeaders = fgetcsv($handle, 0, $delimiter);
        if (!is_array($rawHeaders)) {
            fclose($handle);
            return ['headers' => [], 'rows' => []];
        }

        $headers = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $rawHeaders);
        $rows    = [];

        while (($cols = fgetcsv($handle, 0, $delimiter)) !== false) {
            // Ignora linhas completamente vazias
            if (count($cols) === 1 && trim((string) $cols[0]) === '') {
                continue;
            }

            $assoc = [];
            foreach ($headers as $i => $header) {
                if ($header === '') {
                    continue;
                }
                $assoc[$header] = trim((string) ($cols[$i] ?? ''));
            }
            $rows[] = $assoc;
        }

        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function validateProductRow(array $row): array
    {
        $errors = [];

        foreach ($row as $col => $val) {
            if ($this->validator->hasFormulaInjection($val)) {
                $errors[] = "Possível Formula Injection detectada na coluna '{$col}'.";
            }
        }

        $codigo     = $row['codigo'] ?? '';
        $nome       = $row['nome'] ?? '';
        $fabricante = $row['fabricante'] ?? '';
        $tipo       = mb_strtolower($row['tipo'] ?? '');
        $categoria  = mb_strtolower($row['categoria'] ?? '');

        if ($codigo === '' || mb_strlen($codigo) > 64) {
            $errors[] = "Campo 'codigo' obrigatório (máx. 64 caracteres).";
        }
        if ($nome === '' || mb_strlen($nome) > 255) {
            $errors[] = "Campo 'nome' obrigatório (máx. 255 caracteres).";
        }
        if ($fabricante === '' || mb_strlen($fabricante) > 255) {
            $errors[] = "Campo 'fabricante' obrigatório (máx. 255 caracteres).";
        }
        if (!in_array($tipo, self::PRODUCT_TIPOS, true)) {
            $errors[] = "Campo 'tipo' inválido ('{$tipo}'). Permitidos: " . implode(', ', self::PRODUCT_TIPOS) . '.';
        }
        if (!in_array($categoria, self::PRODUCT_CATEGORIAS, true)) {
            $errors[] = "Campo 'categoria' inválido ('{$categoria}').";
        }

        $requerLote   = $this->parseBool($row['requer_lote'] ?? '1', true);
        $requerSerial = $this->parseBool($row['requer_numero_serie'] ?? '0', false);

        return [
            'errors'     => $errors,
            'normalized' => [
                'codigo'              => $codigo,
                'nome'                => $nome,
                'fabricante'          => $fabricante,
                'tipo'                => $tipo,
                'categoria'           => $categoria,
                'requer_lote'         => $requerLote,
                'requer_numero_serie' => $requerSerial,
            ],
        ];
    }

    private function validateBillingRow(array $row, int $tenantId): array
    {
        $errors = [];

        foreach ($row as $col => $val) {
            if ($this->validator->hasFormulaInjection($val)) {
                $errors[] = "Possível Formula Injection detectada na coluna '{$col}'.";
            }
        }

        $surgeryId   = $row['surgery_id'] ?? '';
        $documentRef = $row['document_ref'] ?? '';
        $lineKey     = $row['business_line_key'] ?? '';
        $productCode = $row['product_code'] ?? '';
        $qtyRaw      = str_replace(',', '.', $row['quantity'] ?? '');
        $priceRaw    = isset($row['unit_price']) && $row['unit_price'] !== '' ? str_replace(',', '.', $row['unit_price']) : null;
        $currency    = strtoupper($row['currency'] ?? '');
        $lineType    = mb_strtolower($row['line_type'] ?? 'charge') ?: 'charge';

        $surgery = ctype_digit($surgeryId)
            ? Surgery::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->whereKey((int) $surgeryId)->first()
            : null;
        if (!$surgery) {
            $errors[] = "Cirurgia '{$surgeryId}' não encontrada no tenant autenticado.";
        }

        if ($documentRef === '' || mb_strlen($documentRef) > 100) {
            $errors[] = "Campo 'document_ref' obrigatório (máx. 100 caracteres).";
        }
        if ($lineKey === '' || mb_strlen($lineKey) > 100) {
            $errors[] = "Campo 'business_line_key' obrigatório (máx. 100 caracteres).";
        }

        $product = $productCode !== ''
            ? ProductTemplate::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('codigo', $productCode)->first()
            : null;
        if (!$product) {
            $errors[] = "Produto '{$productCode}' não encontrado no tenant autenticado.";
        }

        if (!preg_match('/^\d+(\.\d{1,4})?$/', $qtyRaw) || bccomp($qtyRaw, '0', 4) <= 0) {
            $errors[] = "Campo 'quantity' deve ser decimal positivo (> 0).";
        }

        if ($priceRaw !== null && (!preg_match('/^\d+(\.\d{1,4})?$/', $priceRaw) || bccomp($priceRaw, '0', 4) < 0)) {
            $errors[] = "Campo 'unit_price' deve ser decimal não negativo ou vazio.";
        }

        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $errors[] = "Campo 'currency' deve ser código ISO-4217 de 3 letras (ex: BRL, USD).";
        }

        if (!in_array($lineType, ['charge', 'credit_reversal'], true)) {
            $errors[] = "Campo 'line_type' inválido ('{$lineType}'). Use 'charge' ou 'credit_reversal'.";
        }

        return [
            'errors'     => $errors,
            'normalized' => [
                'surgery_id'          => $surgery?->id,
                'document_ref'        => $documentRef,
                'business_line_key'   => $lineKey,
                'product_template_id' => $product?->id,
                'product_code'        => $productCode,
                'quantity'            => $qtyRaw,
                'unit_price'          => $priceRaw,
                'currency'            => $currency,
                'line_type'           => $lineType,
            ],
        ];
    }

    private function parseBool(string $value, bool $default): bool
    {
        $v = mb_strtolower(trim($value));
        if ($v === '') {
            return $default;
        }
        return in_array($v, ['1', 'true', 'sim', 'yes', 's', 'y'], true);
    }
}
