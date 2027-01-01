<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bible passages linked to songs (#1417).
 *
 * `start_verse` and `end_verse` hold book, chapter and verse in one number (Psalm 23:1 is 19023001),
 * so a passage across chapters is one row and two passages overlap when their ranges do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('song_scripture_references', function (Blueprint $table): void {
            $table->id();
            // `songs.id` is a plain unsigned integer.
            $table->unsignedInteger('song_id');
            $table->string('reference', 100);
            $table->unsignedInteger('start_verse');
            $table->unsignedInteger('end_verse');
            $table->string('source', 10);
            $table->decimal('confidence', 4, 3)->nullable();
            $table->timestamps();

            $table->foreign('song_id')->references('id')->on('songs')->cascadeOnDelete();
            // Kept per source, so a suggestion never takes the place of a link added by hand.
            $table->unique(['song_id', 'source', 'start_verse', 'end_verse'], 'song_scripture_references_unique');
            $table->index(['start_verse', 'end_verse']);
        });

        // One row per song the suggester has read, including songs it found nothing for.
        Schema::create('song_scripture_suggestion_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('song_id')->unique();
            $table->uuid('batch_id');
            $table->char('lyrics_hash', 64);
            $table->string('model', 100);
            $table->string('prompt_version', 50);
            $table->unsignedSmallInteger('accepted');
            $table->unsignedSmallInteger('rejected');
            $table->timestamps();

            $table->foreign('song_id')->references('id')->on('songs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('song_scripture_suggestion_runs');
        Schema::dropIfExists('song_scripture_references');
    }
};
