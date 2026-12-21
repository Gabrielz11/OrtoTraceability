<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->char('last_input_fingerprint', 64)->nullable()->after('last_run_id');
            $table->unsignedInteger('reopened_count')->default(0)->after('last_input_fingerprint');
        });

        Schema::create('finding_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('finding_id')->constrained('findings')->cascadeOnDelete();
            $table->enum('resolution_type', [
                'corrected_fact',
                'accepted_exception',
                'dismissed_false_positive',
            ]);
            $table->text('justification');
            $table->foreignId('evidence_object_id')->nullable()->constrained('evidence_objects')->nullOnDelete();
            $table->char('input_fingerprint', 64);
            $table->enum('status', [
                'pending_review',
                'approved',
                'rejected',
                'superseded_by_reopen',
            ])->default('pending_review');
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'finding_id', 'status'], 'finding_resolutions_tenant_finding_status_idx');
        });

        Schema::create('finding_review_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('finding_id')->constrained('findings')->cascadeOnDelete();
            $table->foreignId('finding_resolution_id')->nullable()->constrained('finding_resolutions')->nullOnDelete();
            $table->enum('decision', ['approved', 'rejected', 'reopened']);
            $table->text('notes');
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'finding_id', 'decided_at'], 'finding_review_decisions_tenant_finding_idx');
        });

        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_finding_review_decisions_no_update`;');
            DB::unprepared("
                CREATE TRIGGER `trg_finding_review_decisions_no_update`
                BEFORE UPDATE ON `finding_review_decisions`
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Append-only violation: updates are forbidden on finding_review_decisions.';
            ");

            DB::unprepared('DROP TRIGGER IF EXISTS `trg_finding_review_decisions_no_delete`;');
            DB::unprepared("
                CREATE TRIGGER `trg_finding_review_decisions_no_delete`
                BEFORE DELETE ON `finding_review_decisions`
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Append-only violation: deletes are forbidden on finding_review_decisions.';
            ");
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_finding_review_decisions_no_update;');
            DB::unprepared("
                CREATE TRIGGER trg_finding_review_decisions_no_update
                BEFORE UPDATE ON finding_review_decisions
                BEGIN
                    SELECT RAISE(ABORT, 'Append-only violation: updates are forbidden on finding_review_decisions.');
                END;
            ");

            DB::unprepared('DROP TRIGGER IF EXISTS trg_finding_review_decisions_no_delete;');
            DB::unprepared("
                CREATE TRIGGER trg_finding_review_decisions_no_delete
                BEFORE DELETE ON finding_review_decisions
                BEGIN
                    SELECT RAISE(ABORT, 'Append-only violation: deletes are forbidden on finding_review_decisions.');
                END;
            ");
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_finding_review_decisions_no_update`;');
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_finding_review_decisions_no_delete`;');
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_finding_review_decisions_no_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_finding_review_decisions_no_delete;');
        }

        Schema::dropIfExists('finding_review_decisions');
        Schema::dropIfExists('finding_resolutions');

        Schema::table('findings', function (Blueprint $table) {
            $table->dropColumn(['last_input_fingerprint', 'reopened_count']);
        });
    }
};
