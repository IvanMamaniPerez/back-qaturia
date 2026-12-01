<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_evidence_requests', function (Blueprint $table): void {
            $table->jsonb('capture_plan')->nullable();
        });
        Schema::create('commercial_evidence_images', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained()->restrictOnDelete();
            $table->char('sha256', 64);
            $table->char('perceptual_hash', 16);
            $table->string('visual_signature', 256);
            $table->string('mime_type', 32);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('bytes');
            $table->string('path')->unique();
            $table->timestampTz('captured_at', 6);
            $table->timestampTz('expires_at', 6)->index();
            $table->timestampTz('purged_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->index(['business_id', 'sha256']);
        });
        Schema::create('commercial_evidence_frames', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('evidence_request_id')->constrained('commercial_evidence_requests')->restrictOnDelete();
            $table->foreignUuid('image_id')->constrained('commercial_evidence_images')->restrictOnDelete();
            $table->string('position', 8);
            $table->integer('offset_ms');
            $table->string('timing_quality', 16);
            $table->char('source_sha256', 64);
            $table->timestampsTz(6);
            $table->unique(['evidence_request_id', 'position'], 'commercial_frame_position_unique');
            $table->index('image_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_evidence_frames');
        Schema::dropIfExists('commercial_evidence_images');
        Schema::table('commercial_evidence_requests', fn (Blueprint $table) => $table->dropColumn('capture_plan'));
    }
};
