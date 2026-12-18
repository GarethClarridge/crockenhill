<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A compact loudness fingerprint per song section: one byte per 100 ms (register S18).
 *
 * Used only to tell whether two song sections play the same recording. It holds no sound. The
 * run's RMS log and the section's edges bind it, so a moved edge or a new log is measured again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_section_audio_fingerprints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_section_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('rms_log_path');
            $table->double('start_time');
            $table->double('end_time');
            $table->binary('envelope');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_section_audio_fingerprints');
    }
};
