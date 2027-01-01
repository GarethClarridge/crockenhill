<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\StoreSongScriptureSuggestions;
use App\Exceptions\UnreadableSongScriptureAnswer;
use App\Models\Song;
use App\Models\SongScriptureSuggestionRun;
use App\Services\Song\OpenAiSongScriptureSuggester;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Suggests Bible passages for songs, for the maintainer to check.
 *
 * Kept for good, not a one-shot: run it again as songs are added or their words change. It is never
 * scheduled, and every song it reads is one paid call, dry run included.
 */
class SuggestSongScriptureCommand extends Command
{
    private const int MAX_LIMIT = 100;

    protected $signature = 'songs:suggest-scripture
        {--dry-run : Ask the model and show its answers, without saving them (still a paid call for each song)}
        {--stale : Only songs whose words, model or prompt changed since they were last read}
        {--song=* : Only these song ids, even if already read}
        {--limit=20 : The most songs to read, up to 100}';

    protected $description = 'Suggest Bible passages for songs from their words, for the maintainer to check';

    public function handle(OpenAiSongScriptureSuggester $suggester, StoreSongScriptureSuggestions $store): int
    {
        if (! config('songs.scripture.suggester.enabled')) {
            $this->error('Suggestions are switched off. Set SONG_SCRIPTURE_SUGGESTER_ENABLED=true to allow the paid calls.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_LIMIT]]);
        if ($limit === false) {
            $this->error('The limit must be from 1 to '.self::MAX_LIMIT.'.');

            return self::FAILURE;
        }

        /** @var list<string> $ids */
        $ids = $this->option('song');
        $songs = $this->songs($ids, (bool) $this->option('stale'), $limit);

        if ($ids !== [] && $songs->count() < count(array_unique($ids))) {
            $this->warn('Some of those songs were left out: over the limit, not in the catalogue, or without words.');
        }

        $dryRun = (bool) $this->option('dry-run');
        $batchId = (string) Str::uuid();
        $startedAt = microtime(true);
        $rows = [];
        $rejects = [];
        $confidences = [];
        $read = 0;
        $unreadable = 0;
        $stopped = null;

        foreach ($songs as $song) {
            try {
                $suggestions = $suggester->suggest($song);
            } catch (UnreadableSongScriptureAnswer $exception) {
                $unreadable++;
                $this->warn("Song {$song->id}: {$exception->getMessage()}");

                continue;
            } catch (Throwable $exception) {
                report($exception);
                $stopped = $exception;

                break;
            }

            $read++;
            $label = [$song->id, Str::limit($song->title, 40)];

            foreach ($suggestions->accepted as $suggestion) {
                $confidences[] = $suggestion['confidence'];
                $rows[] = [...$label, $suggestion['span']->reference, number_format($suggestion['confidence'], 2), substr($suggestions->lyricsHash, 0, 12)];
            }
            if ($suggestions->accepted === []) {
                $rows[] = [...$label, '(none)', '', substr($suggestions->lyricsHash, 0, 12)];
            }
            foreach ($suggestions->rejected as $reject) {
                $rejects[] = [...$label, $reject['reference'], $reject['reason']];
            }

            if (! $dryRun) {
                $store->execute($song, $suggestions, $batchId);
            }
        }

        $this->report($rows, $rejects, $confidences);

        Log::info('Song scripture suggestions', [
            'batch_id' => $batchId,
            'dry_run' => $dryRun,
            'model' => OpenAiSongScriptureSuggester::model(),
            'songs_read' => $read,
            'unreadable' => $unreadable,
            'accepted' => count($confidences),
            'rejected' => count($rejects),
            'seconds' => round(microtime(true) - $startedAt, 1),
            'stopped_early' => $stopped !== null,
        ]);

        $this->info("Batch {$batchId}: read {$read} songs, ".count($confidences).' passages suggested, '.count($rejects)." rejected, {$unreadable} unreadable.");
        $this->line($dryRun ? 'Dry run: nothing was saved.' : 'Saved as suggestions. Passages added by hand were not changed.');

        if ($stopped !== null) {
            $this->error('Stopped early: '.$stopped->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Song>
     */
    private function songs(array $ids, bool $staleOnly, int $limit): Collection
    {
        $query = Song::query()
            ->select(['id', 'title', 'lyrics_plain'])
            ->whereNotNull('lyrics_plain')
            ->when($ids !== [], fn ($query) => $query->whereKey($ids));

        $runs = SongScriptureSuggestionRun::query()->get()->keyBy('song_id');
        $model = OpenAiSongScriptureSuggester::model();

        return $query->lazyById()
            ->filter(function (Song $song) use ($ids, $staleOnly, $runs, $model): bool {
                if (blank($song->lyrics_plain)) {
                    return false;
                }

                $run = $runs->get($song->id);
                $stale = $run !== null && (
                    $run->lyrics_hash !== OpenAiSongScriptureSuggester::lyricsHash((string) $song->lyrics_plain)
                    || $run->model !== $model
                    || $run->prompt_version !== OpenAiSongScriptureSuggester::PROMPT_VERSION
                );

                return $staleOnly ? $stale : ($ids !== [] || $run === null || $stale);
            })
            ->take($limit)
            ->values()
            ->collect();
    }

    /**
     * @param  list<list<int|string>>  $rows
     * @param  list<list<int|string>>  $rejects
     * @param  list<float>  $confidences
     */
    private function report(array $rows, array $rejects, array $confidences): void
    {
        $this->table(['Song', 'Title', 'Passage', 'Confidence', 'Words'], $rows);

        if ($rejects !== []) {
            $this->line('Rejected');
            $this->table(['Song', 'Title', 'Answer', 'Why'], $rejects);
        }

        $bands = ['0.90 to 1.00' => 0.9, '0.80 to 0.89' => 0.8, '0.60 to 0.79' => 0.6, 'under 0.60' => 0.0];
        $counts = array_fill_keys(array_keys($bands), 0);
        foreach ($confidences as $confidence) {
            foreach ($bands as $band => $from) {
                if ($confidence >= $from) {
                    $counts[$band]++;

                    break;
                }
            }
        }

        $this->table(['Confidence', 'Passages'], array_map(null, array_keys($counts), array_values($counts)));
    }
}
