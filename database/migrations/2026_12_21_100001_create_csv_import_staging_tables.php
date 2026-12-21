<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->enum('import_type', ['products', 'billing_observations']);
            $table->string('source_system', 64)->default('csv_upload');
            $table->string('original_filename', 255);
            $table->char('file_sha256', 64);
            $table->enum('status', ['staged', 'committed', 'failed'])->default('staged');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('rejected_rows')->default(0);
            $table->unsignedInteger('committed_rows')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('committed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'import_type', 'file_sha256'], 'import_batches_tenant_type_hash_unique');
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('source_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->json('raw_payload');
            $table->json('normalized_payload')->nullable();
            $table->char('row_hash', 64);
            $table->enum('status', ['valid', 'rejected', 'committed'])->default('valid');
            $table->json('error_messages')->nullable();
            $table->string('target_entity_type', 64)->nullable();
            $table->unsignedBigInteger('target_entity_id')->nullable();
            $table->timestamps();

            $table->unique(['import_batch_id', 'row_number'], 'source_records_batch_row_unique');
            $table->index(['tenant_id', 'import_batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_records');
        Schema::dropIfExists('import_batches');
    }
};
