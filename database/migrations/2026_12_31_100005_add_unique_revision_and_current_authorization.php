<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Uma revisão de cada número e no máximo uma autorização vigente por cirurgia.
 */
return new class extends Migration
{
    private const CURRENT_INDEX = 'authorizations_one_confirmed_per_surgery';

    public function up(): void
    {
        // Antes de qualquer escrita: no MySQL, DDL não volta atrás.
        $this->refuseRepeatedRevisions();
        $this->keepOneConfirmedPerSurgery();

        Schema::table('authorizations', function (Blueprint $table) {
            $table->unique(['surgery_id', 'revision']);
            $table->dropIndex(['surgery_id', 'revision']);
        });

        // Vale nulo, que não conta para a unicidade, em toda guia que não esteja confirmada.
        DB::statement('CREATE UNIQUE INDEX ' . self::CURRENT_INDEX
            . " ON authorizations ((CASE WHEN document_state = 'confirmed' THEN surgery_id END))");
    }

    /** Remove só os índices. As guias que passaram a `superseded` continuam assim: a auditoria lê o mesmo resultado. */
    public function down(): void
    {
        Schema::table('authorizations', function (Blueprint $table) {
            $table->dropIndex(self::CURRENT_INDEX);
            $table->index(['surgery_id', 'revision']);
            $table->dropUnique(['surgery_id', 'revision']);
        });
    }

    private function refuseRepeatedRevisions(): void
    {
        $repeated = DB::table('authorizations')
            ->select('surgery_id', 'revision')
            ->groupBy('surgery_id', 'revision')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('surgery_id')->orderBy('revision')
            ->get();

        if ($repeated->isEmpty()) {
            return;
        }

        $rows = $repeated->map(fn ($row) => sprintf(
            'cirurgia %d, revisão %d: guias %s',
            $row->surgery_id,
            $row->revision,
            DB::table('authorizations')->where('surgery_id', $row->surgery_id)->where('revision', $row->revision)->orderBy('id')->pluck('id')->implode(', ')
        ))->implode('; ');

        throw new RuntimeException("Há revisões de autorização repetidas e nada foi alterado. Corrija antes de migrar: {$rows}.");
    }

    /** Fica a que a auditoria já escolhe: vigência mais recente até agora e, no empate, a maior revisão. */
    private function keepOneConfirmedPerSurgery(): void
    {
        $surgeries = DB::table('authorizations')
            ->where('document_state', 'confirmed')
            ->groupBy('surgery_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('surgery_id');

        foreach ($surgeries as $surgeryId) {
            $confirmed = DB::table('authorizations')->where('surgery_id', $surgeryId)->where('document_state', 'confirmed');

            $kept = (clone $confirmed)
                ->orderByRaw('CASE WHEN effective_at <= ? THEN 0 ELSE 1 END', [now()->utc()->format('Y-m-d H:i:s')])
                ->orderByDesc('effective_at')
                ->orderByDesc('revision')
                ->value('id');

            $confirmed->where('id', '!=', $kept)->update(['document_state' => 'superseded']);
        }
    }
};
