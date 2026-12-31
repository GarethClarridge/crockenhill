<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\SongScriptureSuggestions;
use App\Enums\SongScriptureSource;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Models\SongScriptureSuggestionRun;
use App\Services\Song\OpenAiSongScriptureSuggester;
use Illuminate\Support\Facades\DB;

/** Replaces a song's earlier suggestions. Passages added by hand are never touched. */
class StoreSongScriptureSuggestions
{
    public function execute(Song $song, SongScriptureSuggestions $suggestions, string $batchId): void
    {
        DB::transaction(function () use ($song, $suggestions, $batchId): void {
            // Two runs over one song take turns.
            Song::query()->whereKey($song->id)->lockForUpdate()->first(['id']);

            SongScriptureReference::query()
                ->where('song_id', $song->id)
                ->where('source', SongScriptureSource::Ai)
                ->delete();

            foreach ($suggestions->accepted as $suggestion) {
                SongScriptureReference::query()->create([
                    'song_id' => $song->id,
                    'reference' => $suggestion['span']->reference,
                    'start_verse' => $suggestion['span']->startVerse,
                    'end_verse' => $suggestion['span']->endVerse,
                    'source' => SongScriptureSource::Ai,
                    'confidence' => $suggestion['confidence'],
                ]);
            }

            SongScriptureSuggestionRun::query()->updateOrCreate(['song_id' => $song->id], [
                'batch_id' => $batchId,
                'lyrics_hash' => $suggestions->lyricsHash,
                'model' => $suggestions->model,
                'prompt_version' => OpenAiSongScriptureSuggester::PROMPT_VERSION,
                'accepted' => count($suggestions->accepted),
                'rejected' => count($suggestions->rejected),
            ]);
        });
    }
}
