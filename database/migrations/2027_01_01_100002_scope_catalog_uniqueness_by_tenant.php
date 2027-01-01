<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Código de produto e número de série passam a ser únicos por tenant, e não no banco inteiro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_templates', function (Blueprint $table) {
            $table->unique(['tenant_id', 'codigo']);
            $table->dropUnique(['codigo']);
        });

        // Como no ledger, a série do estoque é única dentro do produto.
        Schema::table('stock_items', function (Blueprint $table) {
            $table->unique(['tenant_id', 'product_template_id', 'numero_serie'], 'stock_items_tenant_product_serial_unique');
            $table->dropUnique(['numero_serie']);
        });

        Schema::table('material_items', function (Blueprint $table) {
            $table->unique(['tenant_id', 'numero_serie']);
            $table->dropUnique(['numero_serie']);
        });
    }

    public function down(): void
    {
        // Antes de qualquer alteração: no MySQL, DDL não volta atrás.
        $this->refuseDataThatNoLongerFits();

        Schema::table('material_items', function (Blueprint $table) {
            $table->unique(['numero_serie']);
            $table->dropUnique(['tenant_id', 'numero_serie']);
        });

        Schema::table('stock_items', function (Blueprint $table) {
            $table->unique(['numero_serie']);
            $table->dropUnique('stock_items_tenant_product_serial_unique');
        });

        Schema::table('product_templates', function (Blueprint $table) {
            $table->unique(['codigo']);
            $table->dropUnique(['tenant_id', 'codigo']);
        });
    }

    private function refuseDataThatNoLongerFits(): void
    {
        $problems = [];

        foreach ([
            ['product_templates', 'codigo', 'produtos com o código'],
            ['stock_items', 'numero_serie', 'itens de estoque com a série'],
            ['material_items', 'numero_serie', 'materiais com a série'],
        ] as [$table, $column, $label]) {
            $repeated = DB::table($table)->whereNotNull($column)
                ->groupBy($column)->havingRaw('COUNT(*) > 1')->orderBy($column)->pluck($column);

            foreach ($repeated as $value) {
                $ids = DB::table($table)->where($column, $value)->orderBy('id')->pluck('id')->implode(', ');
                $problems[] = "{$label} {$value} (ids {$ids})";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Os dados já não cabem na regra antiga, de unicidade no banco inteiro, e nada foi alterado: '
                . implode('; ', $problems) . '.');
        }
    }
};
