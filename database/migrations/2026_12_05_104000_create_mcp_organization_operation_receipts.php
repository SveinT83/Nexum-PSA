<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_organization_operation_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('principal_id')->constrained('mcp_principals');
            $table->uuid('organization_id');
            $table->string('environment', 32);
            $table->string('department', 128)->nullable();
            $table->unsignedBigInteger('native_token_id');
            $table->string('tool', 120);
            $table->char('key_hash', 64);
            $table->char('fingerprint', 64);
            $table->uuid('correlation_id');
            $table->string('task_reference', 96)->nullable();
            $table->json('result');
            $table->timestamp('created_at');
            $table->unique(['principal_id', 'organization_id', 'environment', 'tool', 'key_hash'], 'mcp_org_receipt_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_organization_operation_receipts');
    }
};
