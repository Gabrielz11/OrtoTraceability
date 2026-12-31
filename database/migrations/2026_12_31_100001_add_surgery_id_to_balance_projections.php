<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saldo sob custódia pertence a uma cirurgia (D4). A coluna é preenchida pela reconstrução (migration 100004).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('balance_projections', function (Blueprint $table) {
            $table->foreignId('surgery_id')->nullable()->constrained('surgeries')->restrictOnDelete();
            $table->index(['tenant_id', 'surgery_id', 'custody_state'], 'bp_tenant_surgery_state_idx');
        });

        $this->restoreSqliteTriggers();
    }

    public function down(): void
    {
        Schema::table('balance_projections', function (Blueprint $table) {
            $table->dropForeign(['surgery_id']);
            $table->dropIndex('bp_tenant_surgery_state_idx');
            $table->dropColumn('surgery_id');
        });

        $this->restoreSqliteTriggers();
    }

    /** O SQLite recria a tabela para alterar chaves estrangeiras, e os triggers de saldo se perdem. */
    private function restoreSqliteTriggers(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (['insert' => 'INSERT', 'update' => 'UPDATE'] as $suffix => $operation) {
            DB::unprepared("DROP TRIGGER IF EXISTS trg_balance_projections_no_negative_{$suffix};");
            DB::unprepared("
                CREATE TRIGGER trg_balance_projections_no_negative_{$suffix}
                BEFORE {$operation} ON balance_projections
                WHEN NEW.quantity < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Balance projection cannot be negative (BR-004).');
                END;
            ");
        }
    }
};
