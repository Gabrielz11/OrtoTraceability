<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Validade e lote ausentes ficam nulos, sem valor inventado (item #22).
     * Não altera dados existentes.
     */
    public function up(): void
    {
        Schema::table('material_items', function (Blueprint $table) {
            $table->string('lote')->nullable()->change();
            $table->date('validade')->nullable()->change();
        });
    }

    public function down(): void
    {
        $semDados = DB::table('material_items')->whereNull('lote')->orWhereNull('validade')->count();

        if ($semDados > 0) {
            throw new RuntimeException("Rollback recusado: {$semDados} material(is) sem lote ou validade.");
        }

        Schema::table('material_items', function (Blueprint $table) {
            $table->string('lote')->nullable(false)->change();
            $table->date('validade')->nullable(false)->change();
        });
    }
};
