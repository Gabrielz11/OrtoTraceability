<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeactivateUser extends Command
{
    protected $signature   = 'user:deactivate {email}';
    protected $description = 'Desativa um usuário sem apagar o histórico dele.';

    public function handle(SecurityAuditService $audit): int
    {
        return DB::transaction(function () use ($audit) {
            $user = User::where('email', $this->argument('email'))->first();
            if (!$user) {
                $this->error('Usuário não encontrado.');

                return self::FAILURE;
            }

            // Trava os administradores ativos do tenant: duas desativações simultâneas não zeram a lista.
            $admins = User::where('tenant_id', $user->tenant_id)
                ->where('role', 'admin')
                ->whereNull('deactivated_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            $user = User::whereKey($user->id)->lockForUpdate()->first();
            if ($user->deactivated_at !== null) {
                $this->warn('Usuário já está desativado.');

                return self::SUCCESS;
            }

            if ($admins->contains($user->id) && $admins->count() === 1) {
                $this->error('Recusado: é o último administrador ativo do tenant.');

                return self::FAILURE;
            }

            $user->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete();
            $audit->record('user_access', 'user.deactivated', 'user', (string) $user->id, ['role' => $user->role], tenantId: $user->tenant_id);

            $this->info("Usuário {$user->id} desativado.");

            return self::SUCCESS;
        }, 3);
    }
}
