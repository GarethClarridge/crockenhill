<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A talk's voice embedding belongs to its service section, not to a sermon (video plan §4.1f W12).
 *
 * Short talks are published from approved sections, so a section holds the audio the voice is
 * measured on. A row belongs to exactly one of the two: `sermon_id` for a recording, or
 * `service_section_id` for a talk. Expand-only: `sermon_id` stops being required and nothing is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('speaker_embeddings', function (Blueprint $table): void {
            $table->unsignedInteger('sermon_id')->nullable()->change();
            $table->unsignedBigInteger('service_section_id')->nullable()->after('sermon_id');
            $table->foreign('service_section_id')->references('id')->on('service_sections')->cascadeOnDelete();
            $table->unique(['service_section_id', 'model_version']);
        });
    }

    public function down(): void
    {
        Schema::table('speaker_embeddings', function (Blueprint $table): void {
            $table->dropForeign(['service_section_id']);
            $table->dropUnique(['service_section_id', 'model_version']);
            $table->dropColumn('service_section_id');
        });
    }
};
