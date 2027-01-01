<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Data\ScriptureSpan;
use App\Exceptions\UnreadableSongScriptureAnswer;
use App\Models\Song;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Song\OpenAiSongScriptureSuggester;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Scores the passage suggester against songs whose passages are known, before a new prompt or model
 * is trusted. Kept for good, not a one-shot. Saves nothing, and makes one paid call for each song.
 *
 * It passes when at least {@see self::REQUIRED_SHARE} of the expected passages are suggested surely
 * enough to be shown to members, and no wrong passage is. Less sure suggestions are listed only.
 */
class EvaluateSongScriptureCommand extends Command
{
    private const float REQUIRED_SHARE = 0.8;

    protected $signature = 'songs:evaluate-scripture
        {--manifest=tests/Fixtures/SongScriptureEval/manifest.json : The songs and their known passages}';

    protected $description = 'Score the song passage suggester against songs whose passages are known (paid calls)';

    public function handle(OpenAiSongScriptureSuggester $suggester, ScriptureReferenceResolver $resolver): int
    {
        if (! config('songs.scripture.suggester.enabled')) {
            $this->error('Suggestions are switched off. Set SONG_SCRIPTURE_SUGGESTER_ENABLED=true to allow the paid calls.');

            return self::FAILURE;
        }

        try {
            // Read in full first, so a mistake in the manifest costs nothing.
            $cases = $this->cases((string) $this->option('manifest'), $resolver);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $threshold = (float) config('songs.scripture.minimum_confidence');
        $expectedCount = 0;
        $foundCount = 0;
        $wrongCount = 0;
        $unreadable = 0;
        $rows = [];

        foreach ($cases as $case) {
            $expectedCount += count($case['expected']);

            try {
                $suggestions = $suggester->suggest(new Song(['title' => $case['title'], 'lyrics_plain' => $case['lyrics']]))->accepted;
            } catch (UnreadableSongScriptureAnswer $exception) {
                $unreadable++;
                $rows[] = [$case['title'], $exception->getMessage(), '', ''];

                continue;
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Stopped early: '.$exception->getMessage());

                return self::FAILURE;
            }

            $shown = array_column(array_filter($suggestions, fn (array $suggestion): bool => $suggestion['confidence'] >= $threshold), 'span');
            $missed = array_filter($case['expected'], fn (ScriptureSpan $expected): bool => ! array_any($shown, fn (ScriptureSpan $span): bool => $this->matches($span, $expected)));
            $wrong = array_filter($shown, fn (ScriptureSpan $span): bool => ! array_any([...$case['expected'], ...$case['also_allowed']], fn (ScriptureSpan $fair): bool => $this->matches($span, $fair)));

            $foundCount += count($case['expected']) - count($missed);
            $wrongCount += count($wrong);
            $rows[] = [
                $case['title'],
                implode(', ', array_map(fn (array $suggestion): string => $suggestion['span']->reference.' '.number_format($suggestion['confidence'], 2), $suggestions)) ?: '(none)',
                $this->references($missed),
                $this->references($wrong),
            ];
        }

        $this->table(['Song', 'Suggested', 'Missed', 'Wrong'], $rows);
        $this->line('Model '.OpenAiSongScriptureSuggester::model().', prompt '.OpenAiSongScriptureSuggester::PROMPT_VERSION.', counting suggestions rated '.number_format($threshold, 2).' or higher.');
        $this->line("Found {$foundCount} of {$expectedCount} expected passages, {$wrongCount} wrong, {$unreadable} unreadable.");

        if ($wrongCount > 0 || $unreadable > 0 || $foundCount < $expectedCount * self::REQUIRED_SHARE) {
            $this->error('Not good enough to show to members.');

            return self::FAILURE;
        }

        $this->info('Passed.');

        return self::SUCCESS;
    }

    /** Shares a verse with the known passage and stays inside its chapters, so a sweeping answer does not count. */
    private function matches(ScriptureSpan $suggested, ScriptureSpan $known): bool
    {
        return $suggested->startVerse <= $known->endVerse && $suggested->endVerse >= $known->startVerse
            && $suggested->startVerse >= $known->chapterStart() && $suggested->endVerse <= $known->chapterEnd();
    }

    /**
     * @param  array<int, ScriptureSpan>  $spans
     */
    private function references(array $spans): string
    {
        return implode(', ', array_map(fn (ScriptureSpan $span): string => $span->reference, $spans));
    }

    /**
     * @return non-empty-list<array{title: string, lyrics: string, expected: list<ScriptureSpan>, also_allowed: list<ScriptureSpan>}>
     */
    private function cases(string $path, ScriptureReferenceResolver $resolver): array
    {
        $path = str_starts_with($path, '/') ? $path : base_path($path);
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $songs = is_array($manifest) ? ($manifest['songs'] ?? null) : null;

        if (! is_array($songs) || $songs === []) {
            throw new RuntimeException("No songs to evaluate in {$path}.");
        }

        $cases = [];

        foreach ($songs as $song) {
            $title = is_array($song) ? ($song['title'] ?? null) : null;
            $lyrics = is_array($song) ? ($song['lyrics'] ?? null) : null;

            if (! is_string($title) || ! is_string($lyrics) || blank($title) || blank($lyrics)) {
                throw new RuntimeException('Every song in the manifest needs a title and its words.');
            }

            $cases[] = [
                'title' => $title,
                'lyrics' => $lyrics,
                'expected' => $this->spans($song['expected'] ?? null, $title, $resolver),
                'also_allowed' => $this->spans($song['also_allowed'] ?? null, $title, $resolver),
            ];
        }

        return $cases;
    }

    /**
     * @return list<ScriptureSpan>
     */
    private function spans(mixed $references, string $title, ScriptureReferenceResolver $resolver): array
    {
        if (! is_array($references)) {
            throw new RuntimeException("\"{$title}\" needs lists of expected and also_allowed passages.");
        }

        return array_values(array_map(function (mixed $reference) use ($title, $resolver): ScriptureSpan {
            $spans = is_string($reference) ? $resolver->spans($reference) : [];

            if (count($spans) !== 1) {
                throw new RuntimeException("\"{$title}\" has a passage that is not one real passage.");
            }

            return $spans[0];
        }, $references));
    }
}
