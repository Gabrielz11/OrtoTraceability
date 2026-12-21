<?php

namespace App\Modules\Evidence\Application\Services;

use App\Modules\Evidence\Domain\Models\SecurityAuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Hash-chained security audit trail per tenant/stream (P0-07, AT-17, BR-016).
 *
 * Limite conhecido (documentado em 03-architecture-data.md):
 * - A cadeia local de hashes detecta adulteração, remoção intermediária e reordenação.
 * - Não substitui ancoragem externa (P1) contra truncamento final ou reescrita total por DBA com privilégio root.
 */
class SecurityAuditService
{
    public const FORMAT_VERSION = 1;

    private const FORBIDDEN_PHI_KEYS = [
        'paciente', 'patient_name', 'cpf', 'rg', 'data_nascimento', 'birth_date', 'diagnostico', 'prontuario',
    ];

    public function record(
        string $stream,
        string $action,
        string $subjectType,
        string $subjectId,
        array $payload = [],
        ?string $correlationId = null,
        ?int $tenantId = null
    ): SecurityAuditEvent {
        $resolvedTenantId = $tenantId
            ?? (auth()->hasUser() ? auth()->user()->tenant_id : null)
            ?? Tenant::ensureDefault()->id;

        $sanitizedPayload = $this->redactSensitiveKeys($payload);

        return DB::transaction(function () use ($resolvedTenantId, $stream, $action, $subjectType, $subjectId, $sanitizedPayload, $correlationId) {
            // Lock da cabeça do stream por tenant para impedir bifurcação concorrente
            $last = SecurityAuditEvent::withoutGlobalScope('tenant')
                ->where('tenant_id', $resolvedTenantId)
                ->where('stream', $stream)
                ->orderByDesc('sequence')
                ->lockForUpdate()
                ->first();

            $sequence     = $last ? ($last->sequence + 1) : 1;
            $previousHash = $last?->event_hash;
            $recordedAt   = now()->utc()->startOfSecond();

            $eventHash = $this->computeHash(
                formatVersion: self::FORMAT_VERSION,
                tenantId: $resolvedTenantId,
                stream: $stream,
                sequence: $sequence,
                action: $action,
                actorUserId: auth()->id(),
                subjectType: $subjectType,
                subjectId: $subjectId,
                recordedAtIso: $recordedAt->toIso8601ZuluString(),
                payload: $sanitizedPayload,
                previousHash: $previousHash,
            );

            return SecurityAuditEvent::create([
                'tenant_id'      => $resolvedTenantId,
                'stream'         => $stream,
                'sequence'       => $sequence,
                'action'         => $action,
                'actor_user_id'  => auth()->id(),
                'subject_type'   => $subjectType,
                'subject_id'     => $subjectId,
                'correlation_id' => $correlationId,
                'recorded_at'    => $recordedAt,
                'format_version' => self::FORMAT_VERSION,
                'payload'        => $sanitizedPayload,
                'previous_hash'  => $previousHash,
                'event_hash'     => $eventHash,
            ]);
        });
    }

    /**
     * Verifies deterministic ordering, continuity of sequence, previous_hash link,
     * and recomputed SHA-256 event_hash across the entire stream (AT-17).
     *
     * @return array{valid:bool, checked:int, errors:array<int,string>}
     */
    public function verifyStream(int $tenantId, string $stream): array
    {
        $events = SecurityAuditEvent::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('stream', $stream)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        $errors       = [];
        $expectedSeq  = 1;
        $expectedPrev = null;

        foreach ($events as $event) {
            if ((int) $event->sequence !== $expectedSeq) {
                $errors[] = "Lacuna ou reordenação de sequência no evento #{$event->id}: esperado {$expectedSeq}, encontrado {$event->sequence}.";
            }

            if ($event->previous_hash !== $expectedPrev) {
                $errors[] = "Quebra de encadeamento previous_hash no evento #{$event->id} (seq {$event->sequence}).";
            }

            $recomputed = $this->computeHash(
                formatVersion: (int) $event->format_version,
                tenantId: (int) $event->tenant_id,
                stream: (string) $event->stream,
                sequence: (int) $event->sequence,
                action: (string) $event->action,
                actorUserId: $event->actor_user_id !== null ? (int) $event->actor_user_id : null,
                subjectType: (string) $event->subject_type,
                subjectId: (string) $event->subject_id,
                recordedAtIso: $event->recorded_at->copy()->utc()->toIso8601ZuluString(),
                payload: $event->payload ?? [],
                previousHash: $event->previous_hash,
            );

            if (!hash_equals((string) $event->event_hash, $recomputed)) {
                $errors[] = "Hash inválido (adulteração detectada) no evento #{$event->id} (seq {$event->sequence}).";
            }

            $expectedSeq  = ((int) $event->sequence) + 1;
            $expectedPrev = (string) $event->event_hash;
        }

        return [
            'valid'   => empty($errors),
            'checked' => $events->count(),
            'errors'  => $errors,
        ];
    }

    private function computeHash(
        int $formatVersion,
        int $tenantId,
        string $stream,
        int $sequence,
        string $action,
        ?int $actorUserId,
        string $subjectType,
        string $subjectId,
        string $recordedAtIso,
        array $payload,
        ?string $previousHash
    ): string {
        $canonical = [
            'v'        => $formatVersion,
            'tenant'   => $tenantId,
            'stream'   => $stream,
            'seq'      => $sequence,
            'action'   => $action,
            'actor'    => $actorUserId,
            'subjType' => $subjectType,
            'subjId'   => $subjectId,
            'at'       => $recordedAtIso,
            'payload'  => $this->sortKeysRecursive($payload),
            'prev'     => $previousHash ?? 'GENESIS',
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function sortKeysRecursive(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->sortKeysRecursive($v);
            }
        }
        if (!array_is_list($data)) {
            ksort($data);
        }
        return $data;
    }

    private function redactSensitiveKeys(array $data): array
    {
        $clean = [];
        foreach ($data as $k => $v) {
            if (in_array(mb_strtolower((string) $k), self::FORBIDDEN_PHI_KEYS, true)) {
                $clean[$k] = '[REDACTED]';
                continue;
            }
            $clean[$k] = is_array($v) ? $this->redactSensitiveKeys($v) : $v;
        }
        return $clean;
    }
}
