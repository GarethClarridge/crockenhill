<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A compact loudness fingerprint per sermon: one byte per 100 ms (video plan W19, check 1).
 *
 * Used only to tell whether two sermons hold the same audio. It holds no speech. The audio hash
 * binds it to the exact file it was measured on, so a replaced file is measured again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sermon_audio_fingerprints', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('sermon_id')->unique();
            $table->foreign('sermon_id')->references('id')->on('sermons')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->char('audio_sha256', 64);
            $table->unsignedInteger('seconds');
            $table->binary('envelope');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sermon_audio_fingerprints');
    }
};
