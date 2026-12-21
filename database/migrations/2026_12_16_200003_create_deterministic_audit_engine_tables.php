<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rule_versions', function (Blueprint $table) {
            $table->id();
            $table->string('rule_key', 32);
            $table->string('version', 32);
            $table->enum('status', ['published', 'deprecated'])->default('published');
            $table->timestamp('effective_at');
            $table->char('config_hash', 64);
            $table->json('spec')->nullable();
            $table->timestamps();

            $table->unique(['rule_key', 'version']);
        });

        Schema::create('audit_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('surgery_id')->constrained('surgeries')->cascadeOnDelete();
            $table->enum('trigger', ['on_demand', 're_audit', 'scheduled'])->default('on_demand');
            $table->timestamp('reference_time');
            $table->string('rule_set_version', 32)->default('1.0.0');
            $table->json('input_snapshot');
            $table->char('input_snapshot_hash', 64);
            $table->enum('status', ['queued', 'running', 'completed', 'failed'])->default('running');
            $table->enum('overall_outcome', ['PASS', 'FAIL', 'UNKNOWN', 'ERROR'])->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'surgery_id', 'created_at']);
        });

        Schema::create('findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('surgery_id')->constrained('surgeries')->cascadeOnDelete();
            $table->string('rule_key', 32);
            $table->string('subject_key', 120);
            $table->string('stable_key', 255)->unique();
            $table->enum('current_status', [
                'open', 'investigating', 'awaiting_review', 'resolved', 'accepted_exception', 'dismissed',
            ])->default('open');
            $table->enum('last_outcome', ['PASS', 'FAIL', 'UNKNOWN', 'NOT_APPLICABLE']);
            $table->enum('severity', ['info', 'warning', 'high', 'critical'])->default('warning');
            $table->foreignId('last_run_id')->nullable()->constrained('audit_runs')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'current_status', 'severity']);
        });

        Schema::create('finding_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('audit_run_id')->constrained('audit_runs')->cascadeOnDelete();
            $table->foreignId('finding_id')->nullable()->constrained('findings')->nullOnDelete();
            $table->string('rule_key', 32);
            $table->string('rule_version', 32);
            $table->string('subject_key', 120);
            $table->enum('outcome', ['PASS', 'FAIL', 'UNKNOWN', 'NOT_APPLICABLE']);
            $table->enum('severity', ['info', 'warning', 'high', 'critical'])->default('info');
            $table->string('expected_value', 64)->nullable();
            $table->string('observed_value', 64)->nullable();
            $table->string('delta_value', 64)->nullable();
            $table->string('unit', 16)->nullable();
            $table->decimal('potential_amount', 14, 4)->nullable();
            $table->char('currency', 3)->nullable();
            $table->json('evidence_refs')->nullable();
            $table->json('missing_inputs')->nullable();
            $table->text('explanation');
            $table->char('input_fingerprint', 64);
            $table->timestamps();

            $table->unique(['audit_run_id', 'rule_key', 'subject_key'], 'finding_occ_run_rule_subj_unique');
            $table->index(['tenant_id', 'rule_key', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finding_occurrences');
        Schema::dropIfExists('findings');
        Schema::dropIfExists('audit_runs');
        Schema::dropIfExists('rule_versions');
    }
};
