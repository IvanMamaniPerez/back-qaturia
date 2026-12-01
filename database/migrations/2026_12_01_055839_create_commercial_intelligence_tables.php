<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_events', fn (Blueprint $table) => $table->unique(['business_id', 'live_session_id', 'id'], 'commercial_event_tenant_identity'));
        Schema::create('commercial_analyses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('live_session_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('live_event_id')->constrained()->restrictOnDelete();
            $table->string('analyzer_version', 80);
            $table->unsignedInteger('revision')->default(1);
            $table->boolean('active')->default(true);
            $table->string('status', 24)->default('queued');
            $table->jsonb('interpretation')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampsTz(6);
            $table->unique(['business_id', 'live_event_id', 'analyzer_version', 'revision'], 'commercial_analysis_revision_unique');
            $table->index(['business_id', 'live_session_id', 'updated_at', 'id'], 'commercial_analysis_poll_index');
            $table->unique(['business_id', 'live_session_id', 'id'], 'commercial_analysis_tenant_identity');
            $table->foreign(['business_id', 'live_session_id', 'live_event_id'], 'commercial_analysis_event_tenant_fk')->references(['business_id', 'live_session_id', 'id'])->on('live_events')->restrictOnDelete();
        });
        Schema::create('commercial_demand_signals', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('live_session_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('live_event_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('analysis_id')->constrained('commercial_analyses')->restrictOnDelete();
            $table->string('author_key', 64)->nullable();
            $table->string('signal_key', 128);
            $table->string('polarity', 16);
            $table->unique(['live_event_id', 'signal_key'], 'commercial_demand_event_signal_unique');
            $table->index(['business_id', 'live_session_id']);
        });
        Schema::create('commercial_device_capabilities', function (Blueprint $table): void {
            $table->foreignUuid('live_connector_id')->primary()->constrained()->restrictOnDelete();
            $table->uuid('connection_epoch');
            $table->uuid('stream_generation')->nullable();
            $table->boolean('media_available');
            $table->boolean('consent');
            $table->boolean('capture_enabled');
            $table->unsignedInteger('horizon_ms');
            $table->unsignedInteger('remaining_captures');
            $table->timestampTz('expires_at', 6);
            $table->timestampsTz(6);
        });
        Schema::create('commercial_evidence_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('analysis_id')->unique()->constrained('commercial_analyses')->restrictOnDelete();
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('live_session_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('live_event_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('live_connector_id')->constrained()->restrictOnDelete();
            $table->uuid('connection_epoch');
            $table->uuid('stream_generation');
            $table->string('policy_version', 32);
            $table->string('reason_code', 64);
            $table->string('status', 24)->default('pending');
            $table->integer('relative_start_ms');
            $table->integer('relative_end_ms');
            $table->timestampTz('anchor_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->jsonb('result')->nullable();
            $table->char('result_hash', 64)->nullable();
            $table->timestampsTz(6);
            $table->index(['business_id', 'live_session_id', 'live_connector_id', 'updated_at', 'id'], 'commercial_evidence_poll_index');
            $table->foreign(['business_id', 'live_session_id', 'analysis_id'], 'commercial_evidence_analysis_tenant_fk')->references(['business_id', 'live_session_id', 'id'])->on('commercial_analyses')->restrictOnDelete();
            $table->foreign(['business_id', 'live_session_id', 'live_connector_id'], 'commercial_evidence_connector_tenant_fk')->references(['business_id', 'live_session_id', 'id'])->on('live_connectors')->restrictOnDelete();
        });
        Schema::create('commercial_analysis_feedback', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('analysis_id')->constrained('commercial_analyses')->restrictOnDelete();
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('supersedes')->nullable();
            $table->uuid('idempotency_key');
            $table->char('input_hash', 64);
            $table->jsonb('changes');
            $table->text('reason');
            $table->timestampsTz(6);
            $table->unique(['analysis_id', 'idempotency_key'], 'commercial_feedback_dedupe');
        });
        Schema::create('commercial_product_search_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->uuid('product_id');
            $table->uuid('variation_id')->nullable();
            $table->text('alias_search');
            $table->index(['business_id', 'product_id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
            DB::statement("ALTER TABLE commercial_product_search_entries ADD COLUMN alias_tsv tsvector GENERATED ALWAYS AS (to_tsvector('spanish', alias_search)) STORED");
            DB::statement('CREATE INDEX commercial_search_trgm ON commercial_product_search_entries USING gin (alias_search gin_trgm_ops)');
            DB::statement('CREATE INDEX commercial_search_fts ON commercial_product_search_entries USING gin (alias_tsv)');
        }
    }

    public function down(): void
    {
        foreach (['commercial_product_search_entries', 'commercial_analysis_feedback', 'commercial_evidence_requests', 'commercial_device_capabilities', 'commercial_demand_signals', 'commercial_analyses'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('live_events', fn (Blueprint $table) => $table->dropUnique('commercial_event_tenant_identity'));
    }
};
