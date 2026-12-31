<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Evidence\Application\Services\SecurityAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ActivateUser extends Command
{
    protected $signature   = 'user:activate {email}';
    protected $description = 'Reativa um usuário desativado.';

    public function handle(SecurityAuditService $audit): int
    {
        return DB::transaction(function () use ($audit) {
            $user = User::where('email', $this->argument('email'))->lockForUpdate()->first();
            if (!$user) {
                $this->error('Usuário não encontrado.');

                return self::FAILURE;
            }

            if ($user->deactivated_at === null) {
                $this->warn('Usuário já está ativo.');

                return self::SUCCESS;
            }

            $user->forceFill(['deactivated_at' => null])->save();
            $audit->record('user_access', 'user.reactivated', 'user', (string) $user->id, ['role' => $user->role], tenantId: $user->tenant_id);

            $this->info("Usuário {$user->id} reativado.");

            return self::SUCCESS;
        }, 3);
    }
}
