<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Um usuário criado sem perfil explícito passa a receber o de menor privilégio.
 * Não altera usuários existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setDefault('auditor');
    }

    public function down(): void
    {
        $this->setDefault('admin');
    }

    private function setDefault(string $role): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `users` ALTER COLUMN `role` SET DEFAULT '{$role}'");

            return;
        }

        Schema::table('users', function (Blueprint $table) use ($role) {
            $table->enum('role', ['admin', 'instrumentator', 'auditor', 'display'])->default($role)->change();
        });
    }
};
