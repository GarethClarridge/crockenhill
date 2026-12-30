<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\DeadFeedExcision;
use App\Services\ChurchService\JoinSpeechEvidence;
use App\Services\ChurchService\OutputEdgeDecodeWindow;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SongEndStems;
use App\Services\ChurchService\UntrustedWordsMoved;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Media\Audio\SustainedNotesTrack;
use App\Services\Processing\RequiredMediaOutputs;
use App\Support\ServiceArtifactDisk;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Everything the edge rules read about one run: its transcript, sound levels, classifier timeline,
 * sections, decoded words, separated tails, held notes and banked answers. It is the only place a
 * rule's evidence is read from the database or a disk, so a rule is a plain calculation on it.
 *
 * Each reading is made when it is first asked for and kept, so one plan sees one state of the run.
 * Evidence is banked between plans, so an object is built for one plan and never kept for the next.
 *
 * A candidate transcript stands in for the run's own ({@see self::cues()}); nothing is installed on the run.
 *
 * @phpstan-type Cue array{start: float, end: float, text: string}
 * @phpstan-type Word array{start: float, end: float, word: string}
 */
final class OutputEdgeEvidence
{
    public readonly string $processingId;

    public readonly ?float $duration;

    private readonly OutputEdgeWordTimings $timings;

    /** @var array<string, mixed> */
    private array $read = [];

    /** @var list<array{start:float,end:float,window_rule?:string,word_timing?:string,unusable_stretches:list<array{0:float,1:float}>|null}> */
    private array $rejectedReads = [];

    /** Count uses, including cache hits, so one edge cannot inherit another edge's rejection. */
    public function rejectedReads(): int
    {
        return count($this->rejectedReads);
    }

    /** @return list<array{start:float,end:float,window_rule?:string,word_timing?:string,unusable_stretches:list<array{0:float,1:float}>|null}> */
    public function rejectedWindowsSince(int $before): array
    {
        return array_values(array_unique(array_slice($this->rejectedReads, $before), SORT_REGULAR));
    }

    /**
     * @param  list<ServiceSection>|null  $sections  The run's sections in time order; null reads them
     * @param  list<Song>|null  $songs  The songs its sections and service items name; null reads them
     * @param  EvidenceNeeds|null  $needs  Told of whatever is asked for and not found; null when an output is planned to be cut
     */
    public function __construct(
        private readonly MediaProcessingLog $run,
        private readonly ?ChurchServiceTranscript $candidate = null,
        private readonly ?array $sections = null,
        private readonly ?array $songs = null,
        private readonly ?EvidenceNeeds $needs = null,
        ?OutputEdgeWordTimings $timings = null,
    ) {
        $this->timings = $timings ?? app(OutputEdgeWordTimings::class);
        $this->processingId = (string) $run->processing_id;
        $this->duration = $run->duration;
    }

    /** A run's evidence, read afresh; evidence already being read stays the same object. */
    public static function of(MediaProcessingLog|self $run, ?ChurchServiceTranscript $candidate = null): self
    {
        return $run instanceof self ? $run : new self($run, $candidate);
    }

    /** The same evidence with no candidate in the transcript's place: another section's own plan reads the run's. */
    public function onRecordedTranscript(): self
    {
        return $this->candidate === null ? $this : new self($this->run, null, $this->sections, $this->songs, $this->needs);
    }

    /**
     * The same evidence with the words whose times cannot be trusted said as early, and as late, as they could have been
     * ({@see UntrustedWordsMoved}). None where every word read so far is timed properly, while evidence is still being
     * gathered, or for evidence already moved.
     *
     * @return list<self>
     */
    public function withUntrustedWordsMoved(): array
    {
        if ($this->rejectedReads === [] || $this->needs !== null || $this->timings instanceof UntrustedWordsMoved) {
            return [];
        }

        // Kept, so that every output of the run is tried against one reading of its words.
        return $this->once('untrusted words moved', fn (): array => array_map(function (bool $late): self {
            $moved = new self($this->run, $this->candidate, $this->sections, $this->songs,
                timings: new UntrustedWordsMoved(app(OutputEdgeDecodeWindow::class), $this->timings, $this->levels(), $late));
            // What does not rest on a decoded word is the same either way, and slow to read again.
            $moved->read = array_filter($this->read, static fn (string $key): bool => in_array($key, ['cues', 'levels', 'timeline', 'sections', 'songs', 'notes', 'video', 'dead feed', 'dead feed identity'], true)
                || str_starts_with($key, 'lyrics '), ARRAY_FILTER_USE_KEY);

            return $moved;
        }, [false, true]));
    }

    /**
     * The transcript the plan is made from: the candidate's, or the run's own.
     *
     * @return list<Cue>
     */
    public function cues(): array
    {
        return $this->candidate->cues ?? $this->recordedCues();
    }

    /**
     * The run's own transcript, whatever candidate is being tried: a banked answer about the sermon's end was
     * asked of this one, and its identity holds it.
     *
     * @return list<Cue>
     */
    public function recordedCues(): array
    {
        return $this->once('cues', fn (): array => $this->timings->cues($this->run));
    }

    /** The run's sound levels, or null when it has no level log. */
    public function levels(): ?SoundLevels
    {
        return $this->once('levels', function (): ?SoundLevels {
            $levels = app(OutputEdgeDecodeWindow::class)->levels($this->run);

            return $levels === null ? null : new SoundLevels($levels['samples'], $levels['threshold']);
        });
    }

    /**
     * Mixed speech and music can score below the classifier's usual 0.5 threshold.
     * Missing coverage counts as possible speech from the outset.
     */
    public function firstPossibleSpeech(float $from, float $until): ?float
    {
        $timeline = $this->timeline();
        $index = $timeline?->windowAt($from);
        if ($timeline === null || $index === null || $until > $timeline->end()) {
            return $from;
        }
        for (; $index < $timeline->windowCount(); $index++) {
            $window = $timeline->windows[$index];
            if ($window['start'] >= $until) {
                break;
            }
            if ($window['speech'] >= 0.2) {
                return max($from, $window['start']);
            }
        }

        return null;
    }

    /** The run's classifier timeline, or null when it has none or it cannot be read. */
    public function timeline(): ?AudioTimeline
    {
        return $this->once('timeline', function (): ?AudioTimeline {
            $path = $this->run->audio_timeline_path;

            if (! is_string($path) || $path === '') {
                return null;
            }

            try {
                return AudioTimeline::fromJson((string) Storage::disk(ServiceArtifactDisk::for($path))->get($path));
            } catch (Throwable) {
                return null;
            }
        });
    }

    /**
     * The run's sections in time order.
     *
     * @return Collection<int, ServiceSection>
     */
    public function sections(): Collection
    {
        return $this->once('sections', fn (): Collection => new Collection($this->sections ?? array_values($this->run->serviceSections()->orderBy('start_time')->orderBy('id')->get()->all())));
    }

    /**
     * The run's song sections in time order.
     *
     * @return Collection<int, ServiceSection>
     */
    public function songSections(): Collection
    {
        return $this->sections()->filter(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Song)->values();
    }

    /** The lyrics of the song a section is bound to, if any. */
    public function lyricsOf(ServiceSection $section): ?string
    {
        $songId = $section->resolvedSongId();

        return $songId === null ? null : $this->once('lyrics '.$songId, fn (): ?string => $this->songs === null
            ? Song::query()->whereKey($songId)->value('lyrics_plain')
            : array_find($this->songs, static fn (Song $song): bool => $song->id === $songId)?->lyrics_plain);
    }

    /**
     * The songs the run's song sections and its service's items name.
     *
     * @return Collection<int, Song>
     */
    public function serviceSongs(): Collection
    {
        return $this->once('songs', function (): Collection {
            if ($this->songs !== null) {
                return new Collection($this->songs);
            }

            $songIds = array_unique(array_filter([
                ...$this->songSections()->map(static fn (ServiceSection $section): ?int => $section->resolvedSongId())->all(),
                ...($this->run->churchService?->items()->pluck('song_id')->all() ?? []),
            ]));

            return new Collection(Song::query()->whereKey($songIds)->get(['id', 'title', 'alternate_title'])->all());
        });
    }

    /**
     * The word-timing window at an edge ({@see OutputEdgeWordTimings::timingWindow()}).
     *
     * @param  list<Cue>  $cues
     * @return array{start: float, end: float, cues: list<Cue>, between?: true, window_rule?: string, left_boundary?: string, right_boundary?: string}|null
     */
    public function timingWindow(array $cues, float $edge, bool $spokenStart = false): ?array
    {
        $window = $this->timings->timingWindow($cues, $edge, $this->duration);
        // Only retry the opening the transcript and decoder agree on. A shared
        // boundary may instead be timed from the previous line's closing words.
        if (! $spokenStart || $window === null || count($window['cues']) !== 1 || abs($window['cues'][0]['start'] - $edge) > 0.001) {
            return $window;
        }
        $decoded = $this->decode([...$window, 'spoken_start' => true]);
        $first = DecodedWords::normalize($decoded['spoken_words'][0]['word'] ?? '');
        if (($decoded['unusable'] ?? false) || ($first !== '' && str_starts_with(DecodedWords::normalize($window['cues'][0]['text']).' ', $first.' ')
            && OutputEdgeWordTimings::impossibleOpening($decoded['tokens']))) {
            $retry = [...$window, 'window_rule' => OutputEdgeWordTimings::SPOKEN_RETRY];
            try {
                $this->decode($retry);

                return $retry;
            } catch (OutputEdgeTimingsMissing $missing) {
                // Preparation must gather the retry before planning again. A read-only
                // replay of a pre-retry recording can still reproduce its saved cut.
                if ($this->needs !== null) {
                    throw $missing;
                }
            }
        }

        return $window;
    }

    /**
     * The wide text window at an edge ({@see OutputEdgeWordTimings::window()}).
     *
     * @param  list<Cue>  $cues
     * @return array{start: float, end: float, cues: list<Cue>, between?: true, window_rule?: string, left_boundary?: string, right_boundary?: string}|null
     */
    public function wideWindow(array $cues, float $edge): ?array
    {
        return $this->timings->window($cues, $edge, $this->duration, levels: $this->levels()?->toArray());
    }

    /**
     * The window a spoken start is judged in ({@see OutputEdgeWordTimings::leadInWindow()}).
     *
     * @param  list<Cue>  $cues
     * @return array{start: float, end: float, window_rule: string}
     */
    public function leadInWindow(array $cues, float $start): array
    {
        return $this->timings->leadInWindow($cues, $start, $this->duration);
    }

    /**
     * The words decoded in a window: `words` joined from the decoder's `tokens`, and `spoken_words` without
     * its descriptions of sound.
     *
     * @param  array{start: float, end: float, cues?: list<Cue>, window_rule?: string, word_timing?: string}  $window
     * @return array<string, mixed>
     *
     * @throws OutputEdgeTimingsMissing When the window has not been decoded
     */
    public function decode(array $window): array
    {
        $key = 'decode '.serialize(array_map(static fn (string $part): mixed => $window[$part] ?? null, ['start', 'end', 'window_rule', 'word_timing']));
        $decoded = $this->once($key, function () use ($window): array|OutputEdgeTimingsMissing {
            try {
                return $this->timings->read($this->run, $window);
            } catch (OutputEdgeTimingsMissing $missing) {
                return $missing;
            }
        });

        if ($decoded instanceof OutputEdgeTimingsMissing) {
            if ($this->needs !== null) {
                $words = $this->timings;
                $this->needs->noteWindow($words->kind($words->identity($this->run, $window)), $window);
            }

            throw $decoded;
        }

        if ($decoded['unusable'] ?? false) {
            $this->rejectedReads[] = [...array_intersect_key($window, array_flip(['start', 'end', 'window_rule', 'word_timing'])), 'unusable_stretches' => $decoded['unusable_stretches']];
        }

        return $decoded;
    }

    /**
     * Asks for windows a cut is read from, before or whether or not a rule reads them. It gathers nothing, and says
     * nothing when an output is planned to be cut.
     *
     * @param  array<array-key, array{start: float, end: float, cues?: list<Cue>, window_rule?: string, word_timing?: string}>  $windows
     */
    public function ask(array $windows): void
    {
        if ($this->needs === null) {
            return;
        }

        foreach ($windows as $window) {
            try {
                $this->decode($window);
            } catch (OutputEdgeTimingsMissing) {
                // Noted, which is all that was wanted.
            }
        }
    }

    /**
     * Asks for the words around an edge, as they place it and as wide text.
     *
     * @param  list<Cue>  $cues
     */
    public function askAround(array $cues, float $edge, bool $spokenStart = false): void
    {
        if ($this->needs !== null) {
            $this->ask(array_filter([$this->wideWindow($cues, $edge)]));
            try {
                $this->ask(array_filter([$this->timingWindow($cues, $edge, $spokenStart)]));
            } catch (OutputEdgeTimingsMissing) {
                // The first pass requested the original window.
            }
        }
    }

    /**
     * Asks for the answer to where a sermon beside a song ends (K16).
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans  The sermon output's parts
     * @param  int|null  $part  An earlier part's index; null for the output's end
     */
    public function askWhereTheSermonEnds(array $spans, ?int $part): void
    {
        $this->needs?->note(EvidenceStage::SermonEnd, 'sermon end '.($part ?? 'last'), ['spans' => $spans, 'part' => $part]);
    }

    /**
     * Reads for another output's plan, or measures a cut a second way, without asking for anything
     * ({@see EvidenceNeeds::unasked()}).
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function unasked(Closure $read): mixed
    {
        return $this->needs === null ? $read() : $this->needs->unasked($read);
    }

    /**
     * Every word the run's edge decodes heard ({@see OutputEdgeWordTimings::heardWords()}).
     *
     * @return list<Word>
     */
    public function heardWords(bool $spokenOnly = false): array
    {
        return $this->once('heard '.(int) $spokenOnly, fn (): array => $this->timings->heardWords($this->run, spokenOnly: $spokenOnly));
    }

    /**
     * Every decoded window, the wide ones among them ({@see OutputEdgeWordTimings::bankedWindows()}).
     *
     * @return list<array{start: float, end: float, words: list<Word>}>
     */
    public function decodedWindows(): array
    {
        return $this->once('windows', fn (): array => $this->timings->bankedWindows($this->run, includeWide: true));
    }

    /**
     * The voice and instruments separated around a song's cut ({@see SongEndStems::read()}).
     *
     * @return array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null
     */
    public function stems(float $cut, ?float $tailEnd = null): ?array
    {
        $stems = $this->once('stems '.serialize([$cut, $tailEnd]), fn (): ?array => app(SongEndStems::class)->read($this->run, $cut, $tailEnd));

        if ($stems === null && $this->needs !== null) {
            $separation = app(SongEndStems::class);
            $this->needs->note(EvidenceStage::SongStems, $separation->kind($separation->identity($this->run, $cut, $tailEnd)), ['cut' => $cut, 'tail_end' => $tailEnd]);
        }

        return $stems;
    }

    /**
     * The stretch a separated-instruments file covers ({@see SongEndStems::instrumentsWindow()}).
     *
     * @param  array{disk: string, path: string}  $instruments
     * @return array{start: float, end: float}|null
     */
    public function instrumentsWindow(array $instruments): ?array
    {
        return app(SongEndStems::class)->instrumentsWindow($this->run, $instruments);
    }

    /** The held notes measured in the recording, or null when they have not been. */
    public function sustainedNotes(): ?SustainedNotesTrack
    {
        $notes = $this->once('notes', fn (): ?SustainedNotesTrack => app(SustainedNotes::class)->read($this->run));

        if ($notes === null) {
            $this->needs?->note(EvidenceStage::HeldNotes, SustainedNotes::ARTIFACT_KIND, []);
        }

        return $notes;
    }

    /** Whether the run's output keeps its picture. */
    public function requiresMainVideo(): bool
    {
        return $this->once('video', fn (): bool => app(RequiredMediaOutputs::class)->requiresMainVideo($this->run));
    }

    /**
     * The join check's measures where two parts were cut apart, or null when it was made on other cuts or evidence.
     *
     * @return array<string, mixed>|null
     */
    public function detachedJoin(float $end, float $start): ?array
    {
        return app(JoinSpeechEvidence::class)->recordedJoinAt($this->run, $start, $end);
    }

    /**
     * The join recorded at a cut ({@see JoinSpeechEvidence::recordedJoinAt()}).
     *
     * @return array<string, mixed>|null
     */
    public function recordedJoinAt(float $cut): ?array
    {
        return $this->once('join '.serialize($cut), fn (): ?array => app(JoinSpeechEvidence::class)->recordedJoinAt($this->run, $cut));
    }

    /**
     * The words the join check decoded around a cut ({@see JoinSpeechEvidence::wordsAround()}).
     *
     * @return list<Word>|null
     */
    public function wordsAroundJoin(float $cut): ?array
    {
        return $this->once('join words '.serialize($cut), fn (): ?array => app(JoinSpeechEvidence::class)->wordsAround($this->run, $cut));
    }

    /** @return array{start: float, end: float} */
    public function joinWindow(float $cut): array
    {
        return app(JoinSpeechEvidence::class)->window($cut, $this->duration);
    }

    /**
     * What the dead-feed rule cuts on ({@see DeadFeedExcision::reading()}), or null when it is not all there.
     *
     * @return array{picture: list<array{0: float, 1: float}>, audio: list<array{0: float, 1: float}>, evidence_sha256: string, rms_sha256: string, source: mixed}|null
     */
    public function deadFeed(): ?array
    {
        return $this->once('dead feed', fn (): ?array => app(DeadFeedExcision::class)->reading($this->run));
    }

    public function deadFeedInputIdentity(): string
    {
        return $this->once('dead feed identity', fn (): string => app(DeadFeedExcision::class)->inputIdentity($this->run));
    }

    /**
     * The payloads banked under one kind, in the order they were recorded; one that cannot be read is left out.
     *
     * @return list<array<string, mixed>>
     */
    public function banked(string $kind): array
    {
        return $this->once('banked '.$kind, function () use ($kind): array {
            $payloads = [];

            foreach (ServiceArtifactStorage::recordedFor($this->run) as $entry) {
                if ($entry['kind'] !== $kind) {
                    continue;
                }

                try {
                    $payload = json_decode((string) Storage::disk($entry['disk'])->get($entry['path']), true);
                } catch (Throwable) {
                    continue;
                }

                if (is_array($payload)) {
                    $payloads[] = $payload;
                }
            }

            return $payloads;
        });
    }

    /** A value the run's own processing metadata records, or null. */
    public function recorded(string $key): mixed
    {
        return $this->run->processing_metadata?->raw[$key] ?? null;
    }

    /**
     * What was read, or worked out from what was read, the first time it was asked for. Nothing is kept of a read that
     * raised.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function once(string $key, Closure $read): mixed
    {
        if (! array_key_exists($key, $this->read)) {
            $this->read[$key] = $read();
        }

        return $this->read[$key];
    }
}
