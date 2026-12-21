<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name');
            $table->enum('kind', ['hospital', 'distributor', 'manufacturer', 'insurer']);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'kind']);
        });

        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('code', 64);
            $table->string('name');
            $table->enum('kind', ['warehouse', 'transit', 'hospital_case', 'return_inspection', 'quarantine']);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'kind']);
        });

        Schema::create('device_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_template_id')->constrained('product_templates');
            $table->string('lot_code', 100);
            $table->date('expiry_date')->nullable();
            $table->enum('status', ['active', 'blocked', 'quarantined', 'expired'])->default('active');
            $table->timestamps();

            $table->unique(['tenant_id', 'product_template_id', 'lot_code'], 'device_lots_tenant_product_lot_unique');
            $table->index(['tenant_id', 'lot_code']);
        });

        Schema::create('serialized_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_template_id')->constrained('product_templates');
            $table->foreignId('device_lot_id')->constrained('device_lots');
            $table->string('namespace', 64)->default('manufacturer');
            $table->string('serial_number', 120);
            $table->enum('status', ['available', 'in_transit', 'external_custody', 'consumed', 'quarantined', 'discarded'])->default('available');
            $table->timestamps();

            $table->unique(['tenant_id', 'product_template_id', 'namespace', 'serial_number'], 'serialized_units_namespace_unique');
            $table->index(['tenant_id', 'serial_number']);
        });

        Schema::create('custody_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('event_uuid')->unique();
            $table->enum('event_type', [
                'receipt', 'transfer', 'dispatch', 'receive',
                'consume', 'return', 'inspect_approve', 'inspect_quarantine',
                'discard', 'reversal',
            ]);
            $table->foreignId('surgery_id')->nullable()->constrained('surgeries')->nullOnDelete();
            $table->foreignId('from_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source_system', 64)->default('manual');
            $table->text('reason')->nullable();
            $table->string('correlation_id', 100)->nullable();
            $table->foreignId('reversal_of_event_id')->nullable()->constrained('custody_events')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'surgery_id', 'occurred_at']);
            $table->index(['tenant_id', 'event_type']);
        });

        Schema::create('movement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('custody_event_id')->constrained('custody_events')->cascadeOnDelete();
            $table->foreignId('product_template_id')->constrained('product_templates');
            $table->foreignId('device_lot_id')->nullable()->constrained('device_lots');
            $table->foreignId('serialized_unit_id')->nullable()->constrained('serialized_units');
            $table->decimal('quantity', 14, 4);
            $table->string('uom', 16)->default('EA');
            $table->enum('disposition', ['used', 'opened_unused', 'discarded', 'returned_intact', 'damaged'])->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'device_lot_id']);
            $table->index(['tenant_id', 'serialized_unit_id']);
        });

        Schema::create('balance_projections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('bucket_key', 255)->unique();
            $table->foreignId('product_template_id')->constrained('product_templates');
            $table->foreignId('device_lot_id')->nullable()->constrained('device_lots');
            $table->foreignId('serialized_unit_id')->nullable()->constrained('serialized_units');
            $table->foreignId('location_id')->constrained('locations');
            $table->enum('custody_state', [
                'available', 'in_transit', 'case_custody',
                'return_inspection', 'quarantine', 'consumed', 'discarded',
            ]);
            $table->decimal('quantity', 14, 4)->default(0);
            $table->unsignedBigInteger('version')->default(1);
            $table->timestamps();

            $table->index(['tenant_id', 'product_template_id', 'device_lot_id'], 'bp_tenant_prod_lot_idx');
            $table->index(['tenant_id', 'location_id', 'custody_state'], 'bp_tenant_loc_state_idx');
        });

        Schema::create('idempotency_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('operation', 64);
            $table->string('idempotency_key', 128);
            $table->string('request_hash', 64);
            $table->enum('status', ['processing', 'completed', 'failed'])->default('processing');
            $table->string('result_ref', 128)->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'operation', 'idempotency_key'], 'idempotency_tenant_op_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_records');
        Schema::dropIfExists('balance_projections');
        Schema::dropIfExists('movement_lines');
        Schema::dropIfExists('custody_events');
        Schema::dropIfExists('serialized_units');
        Schema::dropIfExists('device_lots');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('organizations');
    }
};
