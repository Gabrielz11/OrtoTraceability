<?php

use App\Modules\Traceability\Application\Services\ProjectionRebuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Regrava as projeções existentes com a bucket_key por cirurgia. Sem eventos, não faz nada.
 * Sem down(): voltar ao código anterior exige restaurar o backup.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('custody_events')->distinct()->pluck('tenant_id') as $tenantId) {
            app(ProjectionRebuilder::class)->rebuild((int) $tenantId);
        }
    }
};
