<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('surgery_id')->constrained('surgeries')->cascadeOnDelete();
            $table->string('source_system', 64)->default('manual_simulated');
            $table->string('external_document_ref', 120);
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('supersedes_id')->nullable()->constrained('billing_observations')->nullOnDelete();
            $table->enum('document_state', ['draft', 'confirmed', 'superseded', 'voided'])->default('draft');
            $table->enum('completeness_status', ['complete', 'incomplete', 'unknown', 'not_applicable'])->default('unknown');
            $table->timestamp('observed_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('revision_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'surgery_id', 'source_system', 'external_document_ref', 'revision'],
                'billing_obs_unique_revision'
            );
            $table->index(['tenant_id', 'surgery_id', 'document_state'], 'billing_obs_tenant_case_state');
        });

        Schema::create('billing_observation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('billing_observation_id')->constrained('billing_observations')->cascadeOnDelete();
            $table->foreignId('product_template_id')->nullable()->constrained('product_templates')->nullOnDelete();
            $table->string('product_ref', 100);
            $table->string('business_line_key', 128)->nullable();
            $table->enum('line_type', ['charge', 'credit_reversal'])->default('charge');
            $table->foreignId('reverses_line_id')->nullable()->constrained('billing_observation_lines')->nullOnDelete();
            $table->enum('item_category', ['implant_consumable', 'reusable_instrument', 'service', 'unknown'])->default('implant_consumable');
            $table->decimal('quantity', 14, 4);
            $table->string('uom', 16)->default('EA');
            $table->decimal('unit_price', 14, 4)->nullable();
            $table->decimal('total_amount', 14, 4)->nullable();
            $table->char('currency', 3);
            $table->timestamps();

            $table->index(['tenant_id', 'billing_observation_id'], 'billing_lines_obs_idx');
            $table->index(['tenant_id', 'product_template_id'], 'billing_lines_prod_idx');
            $table->index(['tenant_id', 'business_line_key'], 'billing_lines_bizkey_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_observation_lines');
        Schema::dropIfExists('billing_observations');
    }
};
