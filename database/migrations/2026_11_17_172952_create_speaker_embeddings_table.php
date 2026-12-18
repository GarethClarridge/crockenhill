<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One voice embedding per recording and encoder version (video plan §4.1f W12 step 4).
 *
 * Embeddings carry no name: identity comes from the sermon's confirmed preacher when the
 * library is built, so a later correction to a name never leaves a stale copy here. The
 * audio hash binds each embedding to the exact file it was measured on; a replaced file
 * is re-embedded, not reused.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('speaker_embeddings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('sermon_id');
            $table->foreign('sermon_id')->references('id')->on('sermons')->cascadeOnDelete();
            $table->string('provider', 50);
            $table->string('model_version', 100);
            $table->char('audio_sha256', 64);
            $table->string('status', 30);
            $table->json('embedding')->nullable();
            $table->unsignedTinyInteger('window_count')->nullable();
            $table->double('duration_used')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();

            $table->unique(['sermon_id', 'model_version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('speaker_embeddings');
    }
};
