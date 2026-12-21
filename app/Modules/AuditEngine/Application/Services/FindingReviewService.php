<?php

namespace App\Modules\AuditEngine\Application\Services;

use App\Models\User;
use App\Modules\AuditEngine\Domain\Models\Finding;
use App\Modules\AuditEngine\Domain\Models\FindingResolution;
use App\Modules\AuditEngine\Domain\Models\FindingReviewDecision;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use App\Modules\Evidence\Domain\Models\EvidenceObject;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Human review workflow for deterministic audit findings (P0-10, BR-019, BR-025, AT-24, AT-25).
 * Enforces strict separation of duties (proposer != reviewer), mandatory evidence for exceptions,
 * tenant isolation, and append-only review decisions.
 */
class FindingReviewService
{
    public const RESOLUTION_TYPES = [
        'corrected_fact',
        'accepted_exception',
        'dismissed_false_positive',
    ];

    public const REVIEWER_ROLES = ['admin', 'auditor'];

    public function __construct(
        private readonly SecurityAuditService $securityAudit,
    ) {}

    public function startInvestigation(Finding $finding, User $actor, ?string $notes = null): Finding
    {
        $this->assertTenantAccess($finding, $actor);
        $this->assertAuthorizedRole($actor);

        if (!in_array($finding->current_status, ['open', 'investigating'], true)) {
            throw new DomainException("Não é possível iniciar investigação a partir do status '{$finding->current_status}'.");
        }

        return DB::transaction(function () use ($finding, $actor, $notes) {
            $finding->update(['current_status' => 'investigating']);

            $this->securityAudit->record(
                stream: 'finding_review',
                action: 'finding.investigation_started',
                subjectType: 'finding',
                subjectId: (string) $finding->id,
                payload: [
                    'rule_key' => $finding->rule_key,
                    'notes'    => $notes,
                ],
                tenantId: (int) $finding->tenant_id,
            );

            return $finding->fresh();
        });
    }

    public function proposeResolution(
        Finding $finding,
        User $author,
        string $resolutionType,
        string $justification,
        ?EvidenceObject $evidence = null
    ): FindingResolution {
        $this->assertTenantAccess($finding, $author);
        $this->assertAuthorizedRole($author);

        if (!in_array($resolutionType, self::RESOLUTION_TYPES, true)) {
            throw new DomainException("Tipo de resolução inválido: '{$resolutionType}'.");
        }

        $trimmedJustification = trim($justification);
        if (mb_strlen($trimmedJustification) < 10) {
            throw new DomainException('Justificativa obrigatória com no mínimo 10 caracteres.');
        }

        if ($resolutionType === 'accepted_exception' && $evidence === null) {
            throw new DomainException('Exceção aceita exige vínculo obrigatório de evidência documental (BR-019).');
        }

        if ($evidence !== null) {
            if ((int) $evidence->tenant_id !== (int) $finding->tenant_id) {
                throw new DomainException('Evidência informada pertence a outro tenant.');
            }
            if ($evidence->status !== 'active') {
                throw new DomainException('A evidência vinculada precisa estar com status active.');
            }
        }

        if (in_array($finding->current_status, ['resolved', 'accepted_exception', 'dismissed'], true)) {
            throw new DomainException("Achado já encerrado com status '{$finding->current_status}'. Aguarde reabertura antes de nova proposta.");
        }

        $hasPending = FindingResolution::withoutGlobalScope('tenant')
            ->where('finding_id', $finding->id)
            ->where('status', 'pending_review')
            ->exists();

        if ($hasPending) {
            throw new DomainException('Já existe uma proposta de resolução aguardando revisão para este achado.');
        }

        $fingerprint = $finding->last_input_fingerprint
            ?? $finding->occurrences()->latest('id')->value('input_fingerprint')
            ?? hash('sha256', $finding->stable_key);

        return DB::transaction(function () use ($finding, $author, $resolutionType, $trimmedJustification, $evidence, $fingerprint) {
            $resolution = FindingResolution::create([
                'tenant_id'          => (int) $finding->tenant_id,
                'finding_id'         => $finding->id,
                'resolution_type'    => $resolutionType,
                'justification'      => $trimmedJustification,
                'evidence_object_id' => $evidence?->id,
                'input_fingerprint'  => $fingerprint,
                'status'             => 'pending_review',
                'proposed_by'        => $author->id,
            ]);

            $finding->update(['current_status' => 'awaiting_review']);

            $this->securityAudit->record(
                stream: 'finding_review',
                action: 'finding.resolution_proposed',
                subjectType: 'finding_resolution',
                subjectId: (string) $resolution->id,
                payload: [
                    'finding_id'         => $finding->id,
                    'rule_key'           => $finding->rule_key,
                    'resolution_type'    => $resolutionType,
                    'evidence_object_id' => $evidence?->id,
                    'input_fingerprint'  => $fingerprint,
                    'proposed_by'        => $author->id,
                ],
                tenantId: (int) $finding->tenant_id,
            );

            return $resolution->load(['finding', 'evidence', 'proposer']);
        });
    }

    public function reviewResolution(
        FindingResolution $resolution,
        User $reviewer,
        string $decision,
        string $notes
    ): FindingReviewDecision {
        $finding = $resolution->finding()->withoutGlobalScope('tenant')->firstOrFail();

        $this->assertTenantAccess($finding, $reviewer);
        $this->assertAuthorizedRole($reviewer);

        if ((int) $resolution->tenant_id !== (int) $reviewer->tenant_id) {
            throw new DomainException('Resolução fora do escopo do tenant autenticado.');
        }

        if ($resolution->status !== 'pending_review') {
            throw new DomainException("Esta proposta não está pendente de revisão (status atual: '{$resolution->status}').");
        }

        // Segregação estrita de funções (BR-019 / AT-24): autor != revisor (mesmo admin)
        if ((int) $resolution->proposed_by === (int) $reviewer->id) {
            throw new DomainException('Violação de segregação de funções (BR-019): o autor da proposta não pode revisar ou aprovar a própria resolução.');
        }

        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new DomainException("Decisão de revisão inválida: '{$decision}'. Use 'approved' ou 'rejected'.");
        }

        $trimmedNotes = trim($notes);
        if (mb_strlen($trimmedNotes) < 5) {
            throw new DomainException('Notas de revisão obrigatórias (mínimo 5 caracteres).');
        }

        return DB::transaction(function () use ($resolution, $finding, $reviewer, $decision, $trimmedNotes) {
            $now = now()->utc();

            $resolution->update([
                'status'      => $decision,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => $now,
            ]);

            $targetFindingStatus = $decision === 'approved'
                ? match ($resolution->resolution_type) {
                    'corrected_fact'           => 'resolved',
                    'accepted_exception'       => 'accepted_exception',
                    'dismissed_false_positive' => 'dismissed',
                }
                : 'investigating';

            $finding->update([
                'current_status' => $targetFindingStatus,
            ]);

            $reviewDecision = FindingReviewDecision::create([
                'tenant_id'             => (int) $finding->tenant_id,
                'finding_id'            => $finding->id,
                'finding_resolution_id' => $resolution->id,
                'decision'              => $decision,
                'notes'                 => $trimmedNotes,
                'reviewer_id'           => $reviewer->id,
                'decided_at'            => $now,
            ]);

            $this->securityAudit->record(
                stream: 'finding_review',
                action: "finding.resolution_{$decision}",
                subjectType: 'finding_review_decision',
                subjectId: (string) $reviewDecision->id,
                payload: [
                    'finding_id'            => $finding->id,
                    'finding_resolution_id' => $resolution->id,
                    'resolution_type'       => $resolution->resolution_type,
                    'decision'              => $decision,
                    'new_finding_status'    => $targetFindingStatus,
                    'proposed_by'           => $resolution->proposed_by,
                    'reviewer_id'           => $reviewer->id,
                ],
                tenantId: (int) $finding->tenant_id,
            );

            return $reviewDecision->load(['finding', 'resolution', 'reviewer']);
        });
    }

    private function assertTenantAccess(Finding $finding, User $user): void
    {
        if ((int) $finding->tenant_id !== (int) $user->tenant_id) {
            throw new DomainException('Achado fora do escopo do tenant autenticado.');
        }
    }

    private function assertAuthorizedRole(User $user): void
    {
        if (!in_array($user->role, self::REVIEWER_ROLES, true)) {
            throw new DomainException('Perfil sem permissão para gerenciar revisão de achados de auditoria.');
        }
    }
}
