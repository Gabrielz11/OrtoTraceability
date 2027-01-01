<?php

use App\Modules\Traceability\Application\Services\LocationProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liga a cirurgia ao hospital cadastrado. A coluna `hospital` continua com o nome, para leitura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->foreignId('hospital_organization_id')->nullable()->after('hospital')
                ->constrained('organizations')->nullOnDelete();
        });

        app(LocationProvisioner::class)->linkSurgeries();
    }

    /** Os hospitais criados continuam cadastrados; aplicar de novo os reencontra pelo nome. */
    public function down(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hospital_organization_id');
        });
    }
};
