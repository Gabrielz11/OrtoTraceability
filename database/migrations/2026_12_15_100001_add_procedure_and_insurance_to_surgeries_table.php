<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->string('procedimento')->nullable()->after('data_hora');
            $table->string('plano_saude')->nullable()->after('hospital');
        });

        Schema::table('surgery_material', function (Blueprint $table) {
            $table->foreignId('stock_item_id')->nullable()->after('material_item_id')->constrained('stock_items')->nullOnDelete();
            $table->boolean('dentro_autorizacao')->nullable()->after('acao');
            $table->text('justificativa_uso')->nullable()->after('dentro_autorizacao');
        });
    }

    public function down(): void
    {
        Schema::table('surgery_material', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_item_id');
            $table->dropColumn(['dentro_autorizacao', 'justificativa_uso']);
        });

        Schema::table('surgeries', function (Blueprint $table) {
            $table->dropColumn(['procedimento', 'plano_saude']);
        });
    }
};
