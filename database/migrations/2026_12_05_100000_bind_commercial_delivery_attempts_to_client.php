<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_delivery_attempts', function (Blueprint $table): void {
            $table->unsignedBigInteger('client_id')->nullable();
            $table->index(['client_id', 'contract_id', 'actor_id', 'created_at'], 'commercial_delivery_client_actor_history');
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_delivery_attempts')->whereNotNull('client_id')->exists()) {
            throw new RuntimeException('Retain customer provenance for Commercial deliveries; use an operational rollback.');
        }

        Schema::table('commercial_delivery_attempts', function (Blueprint $table): void {
            $table->dropIndex('commercial_delivery_client_actor_history');
            $table->dropColumn('client_id');
        });
    }
};
