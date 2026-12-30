<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Data\ChurchServiceTranscript;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Support\MediaProcessingVersion;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Durable edge-only evidence. Readers never decode audio or borrow full-service word timings. */
class OutputEdgeWordTimings
{
    public const SPOKEN_RETRY = 'spoken-start-retry-v2';

    /** The `window_rule` of a spoken start's lead-in decode ({@see self::leadInWindow()}). */
    public const LEAD_IN_RULE = 'spoken-start-lead-in-v1';

    /** How far before a spoken start the sentence it opens in is searched for: sentences run to about 15 s. */
    public const LEAD_IN_REACH = 15.0;

    /** Past the first cue's end, so its last word is heard whole. */
    private const LEAD_IN_MARGIN = 1.0;

    /** How far past a start in a transcript gap the first word is looked for. */
    private const LEAD_IN_FORWARD = 8.0;

    private const LEAD_IN_FORWARD_CAP = 30.0;

    public function __construct(private OutputEdgeDecodeWindow $decodeWindows) {}

    /** @return list<array{start: float, end: float, text: string}> */
    public function cues(MediaProcessingLog $log): array
    {
        $path = $log->serviceTranscriptPath();
        if ($path === null) {
            return [];
        }
        $raw = Storage::disk(ServiceArtifactDisk::for($path))->get($path);
        if (! is_string($raw)) {
            throw new RuntimeException('The transcript required for cue-safe cuts could not be read.');
        }

        return ChurchServiceTranscript::fromArray(json_decode($raw, true, flags: JSON_THROW_ON_ERROR))->cues;
    }

    /**
     * Seconds either side of an edge within which the lines around it make it an edge inside
     * speech: 1117's sermon cut sat 0.15 s after "Amen." and 0.43 s before the next line, touched
     * no cue, and so was never decoded or checked (canary 11 heard the "Amen" lost).
     */
    private const GAP_REACH = 1.0;

    /**
     * The legacy cue window remains the minimum. With RMS evidence, extend to the nearest 0.8 s
     * quiet midpoint each side, capped at 15 s of extra reach from the edge; otherwise
     * retain cue bounds. The eligible cues are those touching the edge, or, for an edge in a short gap between two
     * lines, both lines; a margin of a second either side. Null for an edge in a longer silence,
     * which whole cues place.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @return array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true, window_rule?: string, left_boundary?: string, right_boundary?: string}|null
     */
    public function window(array $cues, float $edge, ?float $duration, ?MediaProcessingLog $log = null, ?array $levels = null): ?array
    {
        $window = $this->timingWindow($cues, $edge, $duration);
        if ($window === null) {
            return null;
        }
        $levels ??= $log === null ? null : $this->decodeWindows->levels($log);
        if ($levels === null) {
            return $window;
        }

        $bounds = $this->decodeWindows->bounds($levels['samples'], $levels['threshold'], $edge, $duration);
        if ($window['start'] < $bounds['start']) {
            $bounds['start'] = $window['start'];
            $bounds['left_boundary'] = 'cue';
        }
        if ($window['end'] > $bounds['end']) {
            $bounds['end'] = $window['end'];
            $bounds['right_boundary'] = 'cue';
        }

        return [...$window, ...$bounds, 'window_rule' => OutputEdgeDecodeWindow::RULE];
    }

    /**
     * The original decode remains the sole word/pause timing source. No RMS or wide identity.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true, window_rule?: string, left_boundary?: string, right_boundary?: string}|null
     */
    public function timingWindow(array $cues, float $edge, ?float $duration): ?array
    {
        $touching = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] <= $edge + 0.001 && $cue['end'] >= $edge - 0.001));
        if ($touching === []) {
            $before = array_filter($cues, static fn (array $cue): bool => $cue['end'] < $edge && $cue['end'] >= $edge - self::GAP_REACH);
            $after = array_filter($cues, static fn (array $cue): bool => $cue['start'] > $edge && $cue['start'] <= $edge + self::GAP_REACH);
            if ($before === [] || $after === []) {
                return null;
            }
            usort($before, static fn (array $a, array $b): int => $b['end'] <=> $a['end']);
            usort($after, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            [$previous, $next] = [$before[0], $after[0]];

            return ['start' => max(0.0, $previous['start'] - 1), 'end' => min($duration ?? INF, $next['end'] + 1), 'cues' => [$previous, $next], 'between' => true];
        }
        $start = min(array_column($touching, 'start'));
        $end = max(array_column($touching, 'end'));

        return ['start' => max(0.0, $start - 1), 'end' => min($duration ?? INF, $end + 1), 'cues' => $touching];
    }

    /**
     * The words a spoken start is judged against (J2, audio-only plan §14.5b): from {@see self::LEAD_IN_REACH}
     * before the start, into the removed section's tail, to the end of the first cue that reaches the
     * start or follows it, with a margin. A start in a transcript gap, which {@see self::timingWindow()}
     * leaves unplaced, is decoded the same way. It is a wide window, so it never joins the heard words
     * the timing guards count ({@see self::bankedWindows()}).
     *
     * The window depends on the span's own start and the cues alone, never on a neighbouring span, so the
     * edge step and the plan derive the same one.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, window_rule: string}
     */
    public function leadInWindow(array $cues, float $start, ?float $duration): array
    {
        $first = null;
        foreach ($cues as $cue) {
            if ($cue['end'] > $start + 0.001 && ($first === null || $cue['end'] < $first['end'])) {
                $first = $cue;
            }
        }
        $end = $first === null ? $start + self::LEAD_IN_FORWARD : min($first['end'] + self::LEAD_IN_MARGIN, $start + self::LEAD_IN_FORWARD_CAP);

        return ['start' => max(0.0, $start - self::LEAD_IN_REACH), 'end' => min($duration ?? INF, $end), 'window_rule' => self::LEAD_IN_RULE];
    }

    /** @param array{start: float, end: float, cues?: list<array{start: float, end: float, text: string}>, window_rule?: string, word_timing?: string} $window
     * @return array<string, mixed>
     */
    public function identity(MediaProcessingLog $log, array $window): array
    {
        $provider = (string) config('media-processing.service_structure.transcription_service', 'mock');
        $model = match ($provider) {
            'local' => (string) config('media-processing.transcription.local_whisper_model', 'small'),
            'openai' => (string) config('media-processing.service_structure.transcription_model', 'whisper-1'),
            'mock' => 'mock',
            default => throw new RuntimeException('Unknown edge transcription provider: '.$provider),
        };
        $identity = ['processing_id' => $log->processing_id, 'start' => $window['start'], 'end' => $window['end'],
            'model' => $model, 'media_processing' => MediaProcessingVersion::signature()];

        if (isset($window['window_rule'])) {
            $identity['window_rule'] = $window['window_rule'];
        }
        // Aligned decodes come from another server and carry another timing: never one for the other.
        if (isset($window['word_timing'])) {
            $identity['word_timing'] = $window['word_timing'];
        }

        // Existing edge artifacts were exclusively local. Preserve those receipts;
        // every other provider gets its own namespace, even with the same model name.
        return $provider === 'local' ? $identity : [...$identity, 'provider' => $provider];
    }

    /** @param array<string, mixed> $identity */
    public function kind(array $identity): string
    {
        return 'edge-words-'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @param array{start: float, end: float, cues?: list<array{start: float, end: float, text: string}>, window_rule?: string, word_timing?: string} $window
     * @return array<string, mixed>
     */
    public function read(MediaProcessingLog $log, array $window): array
    {
        $identity = $this->identity($log, $window);
        $kind = $this->kind($identity);
        foreach (ServiceArtifactStorage::recordedFor($log) as $entry) {
            if ($entry['kind'] !== $kind) {
                continue;
            }
            try {
                $raw = Storage::disk($entry['disk'])->get($entry['path']);
            } catch (\Throwable) {
                $raw = null;
            }
            $payload = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($payload) && MediaProcessingVersion::matches($payload['identity']['media_processing'] ?? null)
                && ($payload['identity']['processing_id'] ?? null) === $log->processing_id
                && (float) ($payload['identity']['start'] ?? -1) === $window['start']
                && (float) ($payload['identity']['end'] ?? -1) === $window['end']
                && ($payload['identity']['provider'] ?? 'local') === ($identity['provider'] ?? 'local')
                && ($payload['identity']['window_rule'] ?? null) === ($identity['window_rule'] ?? null)
                && ($payload['identity']['word_timing'] ?? null) === ($identity['word_timing'] ?? null)
                && ($payload['identity']['model'] ?? null) === $identity['model'] && is_array($payload['words'] ?? null)) {
                // Null where nothing says which times are bad: the rules read no words as silence, which can place a cut anywhere.
                if (($payload['unusable'] ?? false) && $payload['words'] === []) {
                    return [...$payload, 'words' => [], 'tokens' => [], 'spoken_words' => [], 'unusable_stretches' => null];
                }
                $words = [];
                foreach ($payload['words'] as $word) {
                    if (! is_array($word) || ! is_numeric($word['start'] ?? null) || ! is_numeric($word['end'] ?? null)
                        || ! is_finite((float) $word['start']) || ! is_finite((float) $word['end'])
                        || $word['end'] < $word['start'] || ! is_string($word['word'] ?? null)) {
                        throw new OutputEdgeTimingsMissing('edge_word_timings_missing: invalid cached words for '.$kind);
                    }
                    $timed = ['start' => (float) $word['start'], 'end' => (float) $word['end'], 'word' => $word['word']];
                    if (isset($identity['word_timing'])) {
                        if (! is_numeric($word['aligned_end'] ?? null) || ! is_finite((float) $word['aligned_end'])) {
                            throw new OutputEdgeTimingsMissing('edge_word_timings_missing: unaligned cached words for '.$kind);
                        }
                        $timed['aligned_end'] = (float) $word['aligned_end'];
                    }
                    $words[] = $timed;
                }
                usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
                // The decoder's own tokens, unjoined: joining a punctuation token stretches the word
                // before it to the punctuation's end ({@see SongTailSpeechOnset} counts word lengths).
                $payload['tokens'] = $words;
                // whisper.cpp tokens start a word with a space and continue one without it
                // (" B", "ibles"): a gap between them is inside a word. Providers returning
                // whole words never lead with a space, so only punctuation joins there.
                $spaceMarksWords = array_any($words, static fn (array $word): bool => preg_match('/^\s/u', $word['word']) === 1);
                $payload['words'] = self::lexical($words, $spaceMarksWords);
                // A spoken edge places itself among speech only; a song's edge still reads "*music*" as the music it is.
                $payload['spoken_words'] = self::lexical(self::withoutSoundDescriptions($words), $spaceMarksWords);
                if ($payload['unusable'] ?? false) {
                    $payload['unusable_stretches'] = self::unusableStretches($words, $window['start'], $window['end']) ?: null;
                }

                return $payload;
            }
        }

        throw new OutputEdgeTimingsMissing(
            sprintf('edge_word_timings_missing: run %s window %.6f–%.6f model %s', $log->processing_id, $window['start'], $window['end'], $identity['model']),
            array_intersect_key($window, array_flip(['start', 'end', 'window_rule', 'word_timing'])),
        );
    }

    /** @param list<array{start:float,end:float,word:string}> $tokens */
    public static function retainsOpening(array $tokens, string $line): bool
    {
        $spoken = self::withoutSoundDescriptions($tokens);
        $spaces = array_any($spoken, static fn (array $token): bool => preg_match('/^\s/u', $token['word']) === 1);
        $heard = DecodedWords::normalize(implode(' ', array_column(self::lexical($spoken, $spaces), 'word')));
        $normalized = DecodedWords::normalize($line);
        $opening = implode(' ', array_slice(explode(' ', $normalized), 0, 2));

        return $normalized !== '' && str_starts_with($heard.' ', $opening.' ');
    }

    /** @param list<array{start:float,end:float,word:string}> $tokens */
    public static function impossibleOpening(array $tokens, bool $retry = false): bool
    {
        $letters = array_values(array_filter(self::withoutSoundDescriptions($tokens), static fn (array $token): bool => preg_match('/[\p{L}\p{N}]/u', $token['word']) === 1));
        $spaces = array_any($letters, static fn (array $token): bool => preg_match('/^\s/u', $token['word']) === 1);
        $starts = [];
        foreach (self::lexical($letters, $spaces) as $index => $word) {
            $instant = sprintf('%.3f', $word['start']);
            $starts[$instant] = ($starts[$instant] ?? 0) + 1;
            if ($starts[$instant] >= 3 || (($retry || $index === 0) && $word['end'] - $word['start'] > DecodedWords::SMEARED_ANYWHERE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a decode's times cannot be trusted: around each word drawn out past {@see DecodedWords::SMEARED_ANYWHERE}, and
     * each of three or more put on one instant. Such a word was said somewhere between its neighbours, so the stretch
     * runs from the end of the last word timed properly to the start of the next, or to the end of the window.
     *
     * @param  list<array{start:float,end:float,word:string}>  $tokens
     * @return list<array{0:float,1:float}>
     */
    public static function unusableStretches(array $tokens, float $from, float $to): array
    {
        $letters = array_values(array_filter(self::withoutSoundDescriptions($tokens), static fn (array $token): bool => preg_match('/[\p{L}\p{N}]/u', $token['word']) === 1));
        $words = self::lexical($letters, array_any($letters, static fn (array $token): bool => preg_match('/^\s/u', $token['word']) === 1));
        $instants = array_count_values(array_map(static fn (array $word): string => sprintf('%.3f', $word['start']), $words));
        $stretches = [];
        $open = null;
        $trusted = $from;
        foreach ($words as $word) {
            if ($word['end'] - $word['start'] > DecodedWords::SMEARED_ANYWHERE || $instants[sprintf('%.3f', $word['start'])] >= 3) {
                $open ??= $trusted;

                continue;
            }
            if ($open !== null) {
                $stretches[] = [$open, max($open, $word['start'])];
                $open = null;
            }
            $trusted = $word['end'];
        }

        return $open === null ? $stretches : [...$stretches, [$open, max($open, $to)]];
    }

    /**
     * The decoder's tokens joined into words. whisper.cpp tokens start a word with a space and continue
     * one without it (" B", "ibles"), and a token with no letter or digit joins the word before it.
     *
     * @param  list<array{start: float, end: float, word: string, aligned_end?: float}>  $tokens
     * @return list<array{start: float, end: float, word: string, aligned_end?: float}>
     */
    private static function lexical(array $tokens, bool $spaceMarksWords): array
    {
        $lexical = [];
        foreach ($tokens as $token) {
            if (preg_match('/[\p{L}\p{N}]/u', $token['word']) !== 1
                || ($spaceMarksWords && $lexical !== [] && preg_match('/^\s/u', $token['word']) !== 1)) {
                $last = count($lexical) - 1;
                if ($last >= 0) {
                    $lexical[$last] = [...$lexical[$last], 'word' => $lexical[$last]['word'].trim($token['word']), 'end' => max($lexical[$last]['end'], $token['end'])];
                }

                continue;
            }
            $lexical[] = $token;
        }

        return $lexical;
    }

    /**
     * The decoder's tokens without its own descriptions of sound: "*music*", "*piano music*", "*sigh*"
     * (397 of 45,059 banked windows, 11-30). Canary 163's "*sad music*" over the closing Amen was read
     * as the words "sad" and "music*", which left no pause after the Amen, and the end was cut before
     * it (operator 11-30). A description runs from a token opening on "*" to the next closing on one;
     * an asterisk never closed describes nothing, and its tokens stay. Only spoken edges read words
     * without them: beside a song, "*music*" is the music still sounding (1272's ruled song fade).
     *
     * @template T of array{start: float, end: float, word: string}
     *
     * @param  list<T>  $tokens
     * @return list<T>
     */
    public static function withoutSoundDescriptions(array $tokens): array
    {
        $kept = [];
        $open = null;
        foreach ($tokens as $token) {
            $text = trim($token['word']);
            if ($open === null && str_starts_with($text, '*')) {
                if (mb_strlen($text) > 1 && str_ends_with($text, '*')) {
                    continue;
                }
                $open = [$token];

                continue;
            }
            if ($open !== null) {
                $open[] = $token;
                if (str_ends_with($text, '*')) {
                    $open = null;
                }

                continue;
            }
            $kept[] = $token;
        }

        return $open === null ? $kept : [...$kept, ...$open];
    }

    /**
     * Every word the run's banked edge decodes heard, from each window {@see read()} still accepts:
     * windows overlap, so one decode can hear a word another lost to a dropout.
     *
     * @return list<array{start: float, end: float, word: string}>
     */
    public function heardWords(MediaProcessingLog $log, bool $spokenOnly = false): array
    {
        return array_merge([], ...array_column($this->bankedWindows($log, spokenOnly: $spokenOnly), 'words'));
    }

    /**
     * Accepted lexical decodes, retaining their windows so agreement counts independent hearings.
     * Wide text windows are included only for word ownership, never for timing guards.
     *
     * @return list<array{start: float, end: float, words: list<array{start: float, end: float, word: string}>}>
     */
    public function bankedWindows(MediaProcessingLog $log, bool $includeWide = false, bool $spokenOnly = false): array
    {
        $windows = [];
        // Wide text evidence must never change a timing guard's union of heard words.
        foreach (ServiceArtifactStorage::recordedFor($log) as $entry) {
            if (! str_starts_with($entry['kind'], 'edge-words-')) {
                continue;
            }
            try {
                $raw = Storage::disk($entry['disk'])->get($entry['path']);
            } catch (\Throwable) {
                $raw = null;
            }
            $payload = is_string($raw) ? json_decode($raw, true) : null;
            $identity = is_array($payload) && is_array($payload['identity'] ?? null) ? $payload['identity'] : [];
            if (! $includeWide && ($identity['window_rule'] ?? null) !== null) {
                continue;
            }
            try {
                if (is_numeric($identity['start'] ?? null) && is_numeric($identity['end'] ?? null)) {
                    $window = ['start' => (float) $identity['start'], 'end' => (float) $identity['end']];
                    foreach (['window_rule', 'word_timing'] as $key) {
                        if (isset($identity[$key])) {
                            $window[$key] = $identity[$key];
                        }
                    }
                    $windows[] = ['start' => $window['start'], 'end' => $window['end'], 'words' => $this->read($log, $window)[$spokenOnly ? 'spoken_words' : 'words']];
                }
            } catch (OutputEdgeTimingsMissing) {
                // A decode for another version or model is not this run's evidence.
            }
        }

        return $windows;
    }
}
