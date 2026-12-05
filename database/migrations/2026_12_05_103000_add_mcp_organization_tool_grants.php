<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_access_requests', function (Blueprint $table): void {
            $table->string('scope', 16)->default('customer');
            $table->uuid('organization_id')->nullable();
            $table->string('environment', 32)->nullable();
            $table->unsignedBigInteger('target_user_id')->nullable();
            $table->string('target_kind', 24)->nullable();
            $table->timestamp('grant_expires_at')->nullable();
        });

        Schema::create('mcp_organization_tool_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('principal_id')->constrained('mcp_principals');
            $table->foreignId('user_id')->constrained('user_management');
            $table->string('principal_kind', 24);
            $table->uuid('organization_id');
            $table->string('environment', 32);
            $table->string('department', 128)->nullable();
            $table->string('tool', 120);
            $table->timestamp('expires_at');
            $table->foreignUuid('request_id')->constrained('mcp_access_requests');
            $table->unique(['principal_id', 'organization_id', 'environment', 'tool'], 'mcp_organization_grant_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_organization_tool_grants');
        Schema::table('mcp_access_requests', function (Blueprint $table): void {
            $table->dropColumn(['scope', 'organization_id', 'environment', 'target_user_id', 'target_kind', 'grant_expires_at']);
        });
    }
};
