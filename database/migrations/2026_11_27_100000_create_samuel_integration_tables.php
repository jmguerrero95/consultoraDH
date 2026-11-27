<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_pila_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained('clients')->cascadeOnDelete();

            // Split name fields required by Samuel Empresarial
            $table->string('first_name', 80)->nullable();
            $table->string('second_name', 80)->nullable();
            $table->string('first_last_name', 80)->nullable();
            $table->string('second_last_name', 80)->nullable();

            // Demographics and location codes
            $table->date('birth_date')->nullable();
            $table->date('document_expedition_date')->nullable();
            $table->string('sex_code', 16)->nullable();
            $table->string('neighborhood', 120)->nullable();
            $table->string('landline_phone', 30)->nullable();
            $table->string('department_code', 20)->nullable();
            $table->string('city_code', 20)->nullable();

            // Emergency contact
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 30)->nullable();
            $table->string('emergency_contact_cell', 30)->nullable();

            // PILA & Samuel affiliation parameters
            $table->string('pila_cotizante_type', 10)->nullable();
            $table->string('pila_subtipo_cotizante', 10)->nullable();
            $table->unsignedBigInteger('ibc_cop')->nullable();
            $table->unsignedBigInteger('admin_fee_cop')->nullable();
            $table->string('billing_period_type', 16)->nullable();
            $table->unsignedInteger('samuel_plan_id')->nullable();
            $table->unsignedInteger('samuel_planilla_company_id')->nullable();
            $table->unsignedInteger('samuel_client_tercero_id')->nullable();
            $table->unsignedInteger('samuel_advisor_tercero_id')->nullable();
            $table->string('arl_insurer_code', 20)->nullable();
            $table->unsignedTinyInteger('arl_risk_class')->nullable();
            $table->boolean('eps_enabled')->default(true);
            $table->boolean('afp_enabled')->default(true);
            $table->boolean('ccf_enabled')->default(true);
            $table->string('job_title', 150)->nullable();
            $table->string('job_cargo_id', 30)->nullable();
            $table->string('notes', 200)->nullable();

            $table->json('beneficiaries')->nullable();
            $table->json('additional_services')->nullable();

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('samuel_entity_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('local_type', 40);
            $table->unsignedBigInteger('local_id');
            $table->string('samuel_entity', 40);
            $table->string('samuel_id', 64);
            $table->string('samuel_code', 64)->nullable();
            $table->string('samuel_label', 180)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->foreignId('synced_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['local_type', 'local_id', 'samuel_entity'], 'samuel_mappings_local_unique');
            $table->index(['samuel_entity', 'samuel_id'], 'samuel_mappings_remote_idx');
        });

        Schema::create('samuel_catalog_items', function (Blueprint $table): void {
            $table->id();
            $table->string('catalog', 40);
            $table->string('external_id', 64);
            $table->string('code', 64)->nullable();
            $table->string('label', 200);
            $table->string('parent_id', 64)->nullable();
            $table->boolean('active')->default(true);
            $table->json('payload')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['catalog', 'external_id'], 'samuel_catalog_unique');
            $table->index(['catalog', 'parent_id'], 'samuel_catalog_parent_idx');
        });

        Schema::create('samuel_sync_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('operation', 80);
            $table->string('endpoint', 200);
            $table->string('http_method', 10)->default('GET');
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->string('local_type', 40)->nullable();
            $table->unsignedBigInteger('local_id')->nullable();
            $table->string('samuel_ref', 120)->nullable();
            $table->string('status', 20);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['operation', 'created_at'], 'samuel_logs_op_created_idx');
            $table->index(['local_type', 'local_id'], 'samuel_logs_local_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('samuel_sync_logs');
        Schema::dropIfExists('samuel_catalog_items');
        Schema::dropIfExists('samuel_entity_mappings');
        Schema::dropIfExists('client_pila_profiles');
    }
};
