<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named-speaker evidence (video plan §4.1f W12 step 3; register P9).
 *
 * One extraction per source document (a run's service transcript or an order-of-service
 * email) and input hash; its mentions are what that document says about who preached or
 * spoke, bound to the service they name, which need not be the document's own ("next
 * Sunday … Andrew will be preaching"). Nothing here assigns a preacher.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('speaker_name_extractions', function (Blueprint $table): void {
            $table->id();
            $table->string('source_type', 20);
            $table->unsignedBigInteger('source_id');
            $table->char('input_hash', 64);
            $table->string('extractor_version', 64);
            $table->date('document_date')->nullable();
            $table->string('document_service', 10)->nullable();
            $table->string('status', 20);
            $table->unsignedInteger('mention_count')->default(0);
            $table->json('provenance')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['source_type', 'source_id', 'superseded_at'], 'speaker_name_extractions_source_current_index');
        });

        Schema::create('speaker_name_mentions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('speaker_name_extraction_id')->constrained()->cascadeOnDelete();
            $table->date('target_date')->nullable();
            $table->string('target_service', 10)->nullable();
            $table->string('service_reference', 30);
            $table->string('role', 30);
            $table->string('spoken_name');
            $table->string('organisation')->nullable();
            $table->text('quote');
            $table->double('cue_start')->nullable();
            $table->string('resolution', 30);
            $table->foreignId('preacher_id')->nullable()->constrained()->nullOnDelete();
            $table->json('candidate_preacher_ids')->nullable();
            $table->timestamps();

            $table->index(['target_date', 'target_service', 'role'], 'speaker_name_mentions_target_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('speaker_name_mentions');
        Schema::dropIfExists('speaker_name_extractions');
    }
};
