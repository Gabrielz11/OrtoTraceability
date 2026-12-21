<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('authorizations', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(1)->after('surgery_id');
            $table->foreignId('supersedes_id')->nullable()->after('revision')->constrained('authorizations')->nullOnDelete();
            $table->enum('document_state', ['draft', 'confirmed', 'superseded', 'voided'])->default('draft')->after('status');
            $table->enum('completeness_status', ['complete', 'incomplete', 'unknown', 'not_applicable'])->default('unknown')->after('document_state');
            $table->timestamp('effective_at')->nullable()->after('validade_autorizacao');
            $table->timestamp('confirmed_at')->nullable()->after('effective_at');
            $table->foreignId('confirmed_by')->nullable()->after('confirmed_at')->constrained('users')->nullOnDelete();
            $table->string('source_system', 64)->default('manual')->after('registrado_por');
            $table->text('revision_reason')->nullable()->after('observacoes');

            $table->index(['surgery_id', 'revision']);
            $table->index(['surgery_id', 'document_state', 'effective_at'], 'auth_surgery_state_effective_idx');
        });

        Schema::table('authorization_items', function (Blueprint $table) {
            $table->foreignId('product_template_id')->nullable()->after('authorization_id')->constrained('product_templates')->nullOnDelete();
            $table->string('uom', 16)->default('EA')->after('quantidade_autorizada');
        });
    }

    public function down(): void
    {
        Schema::table('authorization_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_template_id');
            $table->dropColumn('uom');
        });

        Schema::table('authorizations', function (Blueprint $table) {
            $table->dropIndex('auth_surgery_state_effective_idx');
            $table->dropIndex(['surgery_id', 'revision']);
            $table->dropConstrainedForeignId('supersedes_id');
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn([
                'revision', 'document_state', 'completeness_status',
                'effective_at', 'confirmed_at', 'source_system', 'revision_reason',
            ]);
        });
    }
};
