<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_recommendation_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->uuid('live_session_id');
            $table->uuid('actor_id');
            $table->foreign(['business_id', 'live_session_id'], 'commercial_decision_session_tenant_fk')->references(['business_id', 'id'])->on('live_sessions')->restrictOnDelete();
            $table->foreign(['business_id', 'actor_id'], 'commercial_decision_actor_tenant_fk')->references(['team_id', 'id'])->on('users')->restrictOnDelete();
            $table->char('recommendation_key', 64);
            $table->char('evidence_version', 64);
            $table->uuid('idempotency_key');
            $table->string('decision', 16);
            $table->timestampTz('decided_at', 6);
            $table->timestampTz('until_at', 6);
            $table->unique(['business_id', 'live_session_id', 'idempotency_key'], 'commercial_recommendation_decision_idempotency');
            $table->index(['business_id', 'live_session_id', 'recommendation_key', 'decided_at'], 'commercial_recommendation_latest_decision');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_recommendation_decisions');
    }
};
