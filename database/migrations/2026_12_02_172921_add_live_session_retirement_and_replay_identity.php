<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->uuid('source_client_session_id')->nullable();
            $table->index(['business_id', 'source_client_session_id'], 'live_session_source_index');
        });
        Schema::table('commercial_analyses', function (Blueprint $table): void {
            $table->string('cache_key', 100)->nullable();
        });
        Schema::create('live_session_retirements', function (Blueprint $table): void {
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->uuid('client_session_id');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('retired_at', 6);
            $table->timestampTz('completed_at', 6)->nullable();
            $table->primary(['business_id', 'client_session_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_session_retirements');
        Schema::table('commercial_analyses', fn (Blueprint $table) => $table->dropColumn('cache_key'));
        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropIndex('live_session_source_index');
            $table->dropColumn('source_client_session_id');
        });
    }
};
