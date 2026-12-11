<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Agent identity orders require SQLite or MariaDB/MySQL decision guards.');
        }

        Schema::create('mcp_agent_bootstrap_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('installation_id');
            $table->uuid('organization_id');
            $table->string('environment', 32);
            $table->foreignUuid('requester_id')->constrained('mcp_principals');
            $table->foreignUuid('approver_id')->nullable()->constrained('mcp_principals');
            $table->uuid('agent_id');
            $table->string('department', 128);
            $table->string('display_name', 120);
            $table->string('email')->nullable();
            $table->string('task_reference', 96);
            $table->string('decision', 16)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        $immutable = ['id', 'installation_id', 'organization_id', 'environment', 'requester_id', 'agent_id',
            'department', 'display_name', 'email', 'task_reference', 'created_at', 'expires_at'];
        $changed = array_map(static fn (string $field): string => $driver === 'sqlite'
            ? "NEW.{$field} IS NOT OLD.{$field}"
            : "NOT (BINARY NEW.{$field} <=> BINARY OLD.{$field})", $immutable);
        $insertDenied = 'NEW.approver_id IS NOT NULL OR NEW.decision IS NOT NULL OR NEW.decided_at IS NOT NULL'
            .' OR NEW.created_at IS NULL OR NEW.expires_at <= NEW.created_at OR NEW.agent_id = NEW.requester_id';
        $decisionDenied = "OLD.decision IS NOT NULL OR NEW.decision IS NULL OR NEW.decision NOT IN ('approve', 'reject')"
            .' OR NEW.approver_id IS NULL OR NEW.decided_at IS NULL OR NEW.decided_at < OLD.created_at'
            .' OR NEW.decided_at >= OLD.expires_at OR NEW.approver_id IN (OLD.requester_id, OLD.agent_id)'
            .' OR '.implode(' OR ', $changed);
        foreach (['insert' => $insertDenied, 'update' => $decisionDenied, 'delete' => '1=1'] as $event => $denied) {
            $ddl = "CREATE TRIGGER mcp_agent_order_before_{$event} BEFORE {$event} ON mcp_agent_bootstrap_orders FOR EACH ROW";
            DB::unprepared($driver === 'sqlite'
                ? "{$ddl} WHEN {$denied} BEGIN SELECT RAISE(ABORT, 'Agent identity order rejected'); END"
                : "{$ddl} BEGIN IF {$denied} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Agent identity order rejected'; END IF; END");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mcp_agent_bootstrap_orders') && DB::table('mcp_agent_bootstrap_orders')->exists()) {
            throw new RuntimeException('Retain agent identity orders and their decision history when rolling back the application.');
        }

        Schema::dropIfExists('mcp_agent_bootstrap_orders');
    }
};
