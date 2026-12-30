<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Material\Domain\Events\MaterialDiscarded;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Material\Domain\Models\MaterialLifecycleEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;

class CheckMaterialExpirations extends Command
{
    protected $signature   = 'materials:check-expirations';
    protected $description = 'Verifica materiais próximos ao vencimento e vencidos por tenant, gerando alertas isolados.';

    private const TERMINAL_STATUSES = ['implantado_usado', 'descartado', 'devolvido_ao_fornecedor'];

    public function handle(): int
    {
        $cutoff = now()->addDays(30);
        $totalExpired    = 0;
        $totalNearExpiry = 0;

        foreach (Tenant::where('active', true)->get() as $tenant) {
            $systemActorId = User::where('tenant_id', $tenant->id)->orderBy('id')->value('id');

            $materials = Material::forTenant($tenant->id)
                ->whereNotIn('status', self::TERMINAL_STATUSES)
                ->whereNotNull('validade') // sem validade não é vencido nem próximo
                ->where('validade', '<=', $cutoff)
                ->get();

            $expired    = 0;
            $nearExpiry = 0;

            foreach ($materials as $material) {
                if ($material->isExpired()) {
                    $expired++;
                    $this->warn("[Tenant {$tenant->slug}] VENCIDO: [{$this->lote($material)}] {$material->nome}");

                    Event::dispatch(new MaterialDiscarded(
                        materialId: $material->id,
                        actorId:    $systemActorId ?? 0,
                        actorRole:  'system',
                        occurredAt: now()->toISOString(),
                        metadata:   ['reason' => 'expiration_check', 'tenant_id' => $tenant->id, 'validade' => $material->validade->toDateString()],
                    ));
                } else {
                    $nearExpiry++;
                    $daysLeft = now()->diffInDays($material->validade);
                    $this->info("[Tenant {$tenant->slug}] ALERTA: [{$this->lote($material)}] {$material->nome} — vence em {$daysLeft} dia(s)");

                    if ($systemActorId !== null) {
                        MaterialLifecycleEvent::create([
                            'tenant_id'   => $tenant->id,
                            'event_type'  => 'expiry_warning',
                            'material_id' => $material->id,
                            'surgery_id'  => null,
                            'actor_id'    => $systemActorId,
                            'actor_role'  => 'system',
                            'occurred_at' => now(),
                            'payload'     => [
                                'validade'  => $material->validade->toDateString(),
                                'days_left' => $daysLeft,
                                'lote'      => $material->lote,
                            ],
                        ]);
                    }
                }
            }

            AuditEvent::create([
                'tenant_id'     => $tenant->id,
                'actor_user_id' => null,
                'action'        => 'system.expiry_check',
                'entity_type'   => 'system',
                'entity_id'     => 0,
                'before'        => null,
                'after'         => null,
                'metadata'      => [
                    'expired_count'     => $expired,
                    'near_expiry_count' => $nearExpiry,
                    'checked_at'        => now()->toISOString(),
                ],
            ]);

            $totalExpired    += $expired;
            $totalNearExpiry += $nearExpiry;
        }

        $this->line("Verificação concluída: {$totalExpired} vencido(s), {$totalNearExpiry} próximo(s) ao vencimento.");

        return self::SUCCESS;
    }

    private function lote(Material $material): string
    {
        return $material->lote ?: 'sem lote';
    }
}
