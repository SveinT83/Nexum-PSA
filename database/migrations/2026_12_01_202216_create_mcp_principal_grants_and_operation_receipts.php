<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_principals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('user_management');
            $table->unsignedBigInteger('personal_access_token_id')->unique();
            $table->string('kind', 24);
            $table->uuid('organization_id');
            $table->string('environment', 32);
            $table->string('department', 128)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mcp_tool_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('principal_id')->constrained('mcp_principals');
            $table->string('tool', 120);
            $table->string('department', 128)->nullable();
            $table->foreignId('client_id')->constrained('clients');
            $table->unsignedBigInteger('object_id')->default(0);
            $table->unique(['principal_id', 'tool', 'client_id', 'object_id'], 'mcp_grant_scope');
        });
        Schema::create('mcp_access_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('requester_id')->constrained('mcp_principals');
            $table->foreignUuid('target_id')->constrained('mcp_principals');
            $table->foreignUuid('approver_id')->nullable()->constrained('mcp_principals');
            $table->foreignUuid('executor_id')->nullable()->constrained('mcp_principals');
            $table->foreignId('client_id')->nullable()->constrained('clients');
            $table->string('package', 48);
            $table->string('target_department', 128)->nullable();
            $table->string('target_tool', 120)->nullable();
            $table->unsignedBigInteger('object_id')->default(0);
            $table->json('tools');
            $table->string('operation', 12);
            $table->string('status', 16);
            $table->timestamp('expires_at');
            $table->timestamps();
        });
        Schema::create('mcp_operation_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('principal_id')->constrained('mcp_principals');
            $table->string('tool', 120);
            $table->uuid('idempotency_key');
            $table->string('fingerprint', 64);
            $table->unsignedBigInteger('scope_object_id')->nullable();
            $table->unsignedBigInteger('client_id');
            $table->json('result');
            $table->uuid('correlation_id');
            $table->string('task_reference', 96)->nullable();
            $table->timestamps();
            $table->unique(['principal_id', 'tool', 'idempotency_key'], 'mcp_receipts_replay');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_operation_receipts');
        Schema::dropIfExists('mcp_access_requests');
        Schema::dropIfExists('mcp_tool_grants');
        Schema::dropIfExists('mcp_principals');
    }
};
