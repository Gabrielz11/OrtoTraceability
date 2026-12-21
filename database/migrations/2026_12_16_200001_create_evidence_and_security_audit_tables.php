<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evidence_objects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('storage_disk', 32)->default('local');
            $table->string('storage_key', 255);
            $table->string('original_filename', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('byte_size');
            $table->char('sha256', 64);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('supersedes_id')->nullable()->constrained('evidence_objects')->nullOnDelete();
            $table->enum('status', ['active', 'superseded', 'quarantined', 'voided'])->default('active');
            $table->string('source_system', 64)->default('manual');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'sha256']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('evidence_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('evidence_object_id')->constrained('evidence_objects')->cascadeOnDelete();
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');
            $table->string('link_type', 64)->default('supporting_document');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'evidence_object_id', 'entity_type', 'entity_id', 'link_type'],
                'evidence_links_unique_binding'
            );
            $table->index(['tenant_id', 'entity_type', 'entity_id']);
        });

        Schema::create('security_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('stream', 64);
            $table->unsignedBigInteger('sequence');
            $table->string('action', 80);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 64);
            $table->string('subject_id', 64);
            $table->string('correlation_id', 100)->nullable();
            $table->timestamp('recorded_at');
            $table->unsignedSmallInteger('format_version')->default(1);
            $table->json('payload')->nullable();
            $table->char('previous_hash', 64)->nullable();
            $table->char('event_hash', 64);
            $table->timestamps();

            $table->unique(['tenant_id', 'stream', 'sequence'], 'sec_audit_tenant_stream_seq_unique');
            $table->index(['tenant_id', 'action']);
        });

        // Triggers append-only para security_audit_events (MySQL e SQLite)
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_security_audit_events_no_update`;');
            DB::unprepared("
                CREATE TRIGGER `trg_security_audit_events_no_update`
                BEFORE UPDATE ON `security_audit_events`
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Append-only violation: updates are forbidden on security_audit_events.';
            ");
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_security_audit_events_no_delete`;');
            DB::unprepared("
                CREATE TRIGGER `trg_security_audit_events_no_delete`
                BEFORE DELETE ON `security_audit_events`
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Append-only violation: deletes are forbidden on security_audit_events.';
            ");
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_security_audit_events_no_update;');
            DB::unprepared("
                CREATE TRIGGER trg_security_audit_events_no_update
                BEFORE UPDATE ON security_audit_events
                BEGIN
                    SELECT RAISE(ABORT, 'Append-only violation: updates are forbidden on security_audit_events.');
                END;
            ");
            DB::unprepared('DROP TRIGGER IF EXISTS trg_security_audit_events_no_delete;');
            DB::unprepared("
                CREATE TRIGGER trg_security_audit_events_no_delete
                BEFORE DELETE ON security_audit_events
                BEGIN
                    SELECT RAISE(ABORT, 'Append-only violation: deletes are forbidden on security_audit_events.');
                END;
            ");
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_security_audit_events_no_update;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_security_audit_events_no_delete;');
        Schema::dropIfExists('security_audit_events');
        Schema::dropIfExists('evidence_links');
        Schema::dropIfExists('evidence_objects');
    }
};
