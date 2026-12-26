<?php

declare(strict_types=1);

/**
 * Capture ruled endings as self-contained regression fixtures for RuledEndingsRegressionTest
 * (plan §4.5 regression set, 2026-10-14). Read-only against the live database; needs this
 * machine's endings listening rulings in storage/scratch.
 *
 *   RMS_WINDOW=35 vendor/bin/sail php scripts/ruled-endings/capture.php <ids.txt> tests/Fixtures/RuledEndings
 *   vendor/bin/sail php scripts/ruled-endings/capture.php <ids.txt> <review-dir> --current --review-only
 *   vendor/bin/sail php scripts/ruled-endings/capture.php <ids.txt> tests/Fixtures/RuledEndings --current --version=10
 *
 * --review-only exports immutable recorded-output identities and executed spans, without planning
 * or modifying a run. These records identify the media to play; their stored hash must match the
 * file used to build a listening clip. Raw section bounds are never substituted for an output.
 *
 * An id is either an endings-listening id (end-<run>-<sermon|section id>) or a ruling id from
 * tests/Fixtures/Rulings/edge-rulings.json (plan §4.6; built by scripts/rulings/gather.py), whose
 * record becomes the fixture's ruling; one with a `part` captures that inner join of the sermon video (a later
 * part's start or an earlier part's end, {@see SermonVideoPart}), not the video's opening or close. A section ruling with no section id takes the run's section
 * of that type whose edge is nearest the cut heard. A guard id (guard-<date>:<run>-s<section id>-<start|end>)
 * is no ruling: it holds an edge a gate found a candidate rule would wrongly move (977 §1005, 10-21)
 * at the cut it has now, with `expect: keep` and its source saying it was not listened to.
 * Capture only between rounds: the planner is resolved inside a rolled-back transaction on the
 * live database. Rolling back covers the database only, so every disk refuses writes, OpenAI, HTTP, processes and
 * queues are faked, and autocommit is off on the session (the replay harness's guards after 10-29 and 11-07).
 *
 * Each fixture holds what the cut planner reads for that run: the run row, every section, the
 * transcript and audio timeline, sound levels in windows around the section edges (with the
 * threshold the whole file gives, so the trim cannot move it), the banked edge words, sentence
 * answers and sermon-song introduction answers (register K16), the operator's ruling, and the cut
 * the current code gives (`live_cut`).
 *
 * A sermon beside a song whose introduction question was never asked on the live run (any run
 * not through the edge step since K16, 2026-10-16) captures no answer, and its fixture fails on
 * missing evidence: the script warns. The fixtures captured before then carry the model's answers
 * in a `song_introduction` block, which the test replays; keep that block when re-capturing one
 * of them until its live run has been asked.
 */

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\CutReviewEvidence;
use App\Services\ChurchService\DeadFeedExcision;
use App\Services\ChurchService\OutputEdgeDecodeWindow;
use App\Services\ChurchService\SermonSongIntroductionCheck;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\ServiceArtifactDisk;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenAI\Laravel\Facades\OpenAI;
use Tests\Support\RuledEndingsTestCase;
use Tests\Support\SermonVideoPart;
use Tests\Support\UneditedSongPlan;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

require __DIR__.'/ReadOnlyDisks.php';
$songReplay = in_array('--song-replay', $argv, true);
if ($songReplay) {
    if (! $app->environment('local') || ! in_array('--current', $argv, true)
        || ! is_dir($argv[2]) || ! str_starts_with((string) realpath($argv[2]), storage_path('scratch/'))) {
        throw new RuntimeException('Song review requires --current and an existing private scratch directory.');
    }
    UneditedSongPlan::bindBaseline();
    config(['cache.default' => 'array',
        'filesystems.disks' => array_filter(config('filesystems.disks'), static fn (array $disk): bool => $disk['driver'] === 'local')]);
}
guardEveryDisk();
Http::preventStrayRequests();
OpenAI::fake([]);
Process::preventStrayProcesses();
Bus::fake();
Queue::fake();
Mail::fake();
Notification::fake();
$connection = DB::connection();
$connection->setReconnector(static function (): never {
    throw new RuntimeException('ABORT: capture connection was lost; no implicit reconnect is permitted');
});
// SQL-level, which PDO does not track: a transaction InnoDB ends underneath Laravel (a deadlock) leaves later
// writes in a new implicit transaction that the raw ROLLBACK after each plan discards, never committed.
$connection->getPdo()->exec('SET SESSION autocommit = 0');
if ($connection->getReadPdo() !== $connection->getPdo() || (int) $connection->selectOne('select @@session.autocommit as a')->a !== 0) {
    throw new RuntimeException('ABORT: autocommit is still on, or reads use another connection');
}

/** Capture the RMS contexts the planner actually used to compute exact decode identities. */
$windowRecorder = new class extends OutputEdgeDecodeWindow
{
    /** @var list<float> */
    public array $edges = [];

    public function bounds(array $samples, float $threshold, float $edge, ?float $duration): array
    {
        $this->edges[] = max(0.0, min($duration ?? INF, $edge));

        return parent::bounds($samples, $threshold, $edge, $duration);
    }
};
$app->instance(OutputEdgeDecodeWindow::class, $windowRecorder);

// The full pass banked its edge evidence under these (endings-rule/replay.php).
$current = in_array('--current', $argv, true);
// --version=N: the version a run's edge evidence was banked under, when it predates the current one.
$version = array_values(array_filter(array_map(static fn (string $arg): ?int => str_starts_with($arg, '--version=') ? (int) substr($arg, 10) : null, $argv)))[0] ?? null;
$config = [
    'media-processing.media_processing_version' => $version ?? ($current ? (int) config('media-processing.media_processing_version') : 8),
    'media-processing.video_extraction.encoder' => $current ? config('media-processing.video_extraction.encoder') : 'libx264',
    'media-processing.service_structure.transcription_service' => (string) config('media-processing.service_structure.transcription_service'),
    'media-processing.transcription.local_whisper_model' => (string) config('media-processing.transcription.local_whisper_model'),
];
config($config);
// The banked evidence's version signature hashes these whole groups (MediaProcessingVersion::signature()).
foreach (['audio_enhancement', 'audio_treatment', 'video_extraction'] as $group) {
    $config["media-processing.{$group}"] = config("media-processing.{$group}");
}

$keyFile = base_path('storage/scratch/endings-listening/answer-key.json');
$key = json_decode((string) file_get_contents($keyFile), true);
$joined = collect(json_decode((string) file_get_contents(base_path('storage/scratch/endings-rule/joined.json')), true))->keyBy('id');
$ids = array_values(array_filter(array_map('trim', file($argv[1]))));
$outDir = $argv[2];
@mkdir($outDir, 0777, true);

$windowSeconds = (float) (getenv('RMS_WINDOW') ?: 45);
$dropMetadata = ['service_structure_ensemble', 'corpus_rerun', 'media_outputs', 'historic_import', 'processing_fingerprint',
    'video_quality', 'stored_video', 'historic_promotion', 'speaker_identification'];
$sectionColumns = ['id', 'section_type', 'start_time', 'end_time', 'confidence', 'status', 'metadata', 'section_order',
    'publication_status', 'song_match_type', 'title', 'needs_manual_review', 'duration', 'summary', 'source_segment_ids'];

/**
 * @param  Collection<int, ServiceSection>  $sections
 * @return array{songs: list<array{id: int, title: string|null, alternate_title: string|null}>, items: list<array{song_id: int, section_ids: list<int>}>}
 */
$serviceSongs = static function (MediaProcessingLog $log, Collection $sections): array {
    $items = $log->churchService?->items()->whereNotNull('song_id')->get(['id', 'song_id']) ?? collect();
    $byItem = $sections->groupBy('church_service_item_id');

    return [
        'songs' => Song::query()->whereKey($items->pluck('song_id')->unique()->all())->orderBy('id')->get(['id', 'title', 'alternate_title'])
            ->map(static fn (Song $song): array => ['id' => $song->id, 'title' => $song->title, 'alternate_title' => $song->alternate_title])->all(),
        'items' => $items->map(static fn ($item): array => ['song_id' => (int) $item->song_id,
            'section_ids' => ($byItem[$item->id] ?? collect())->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all()])->values()->all(),
    ];
};

$edgeRulings = collect(json_decode((string) file_get_contents(base_path('tests/Fixtures/Rulings/edge-rulings.json')), true)['rulings'])->keyBy('id');
if ($current) {
    $edgeRulings = $edgeRulings->merge(collect(json_decode((string) file_get_contents(base_path('tests/Fixtures/Rulings/recut-20261019.json')), true)['rulings'])->keyBy('id'));
}

/** @param  array{section_id: int}|null  $part  A later part of the sermon video, by the section it opens on */
$cutFor = static function (MediaProcessingLog $log, string $which, string $edge = 'end', ?array $part = null): array {
    if ($which === 'sermon') {
        $plan = app(SermonExtractionPlanResolver::class)->resolve($log);
        $audits = $plan['metadata']['cue_edge_widening'] ?? [];
    } else {
        $plan = app(CueSafeExtractionPlan::class)->forSection($log->serviceSections()->findOrFail((int) $which));
        $audits = $plan['cue_edge_widening'];
    }
    $edges = array_values(array_filter($audits, static fn ($a) => ($a['edge'] ?? null) === $edge));
    $audit = $edges === [] ? null : ($edge === 'start' ? $edges[0] : end($edges));
    $cut = match (true) {
        $plan['segments'] === [] => null,
        $part !== null => (float) $plan['segments'][SermonVideoPart::segmentIndex($plan['segments'],
            $log->serviceSections()->findOrFail($part['section_id'])->only(['id', 'start_time', 'end_time']), $edge)][$edge === 'start' ? 'start_time' : 'end_time'],
        $edge === 'start' => (float) reset($plan['segments'])['start_time'],
        default => (float) end($plan['segments'])['end_time'],
    };
    if ($part !== null && $cut !== null) {
        $audit = array_find($edges, static fn ($a) => abs((float) ($a['time'] ?? $a['original_time'] ?? -1.0) - $cut) <= 0.02);
    }

    return ['kind' => 'planned_cut', 'cut' => $cut, 'reason' => $audit['reason'] ?? null, 'segments' => $plan['segments']];
};

/**
 * The commit the cut came from. Uncommitted application code is named by the hash of its diff, so
 * a candidate's cut is never recorded as the commit's (1212 §2910's held-word candidate, 10-20).
 *
 * @return array{code: string, uncommitted_app_sha256?: string}
 */
$capturedCode = static function (): array {
    $git = 'git -c safe.directory=/var/www/html -C /var/www/html';
    $head = trim((string) shell_exec("{$git} rev-parse --short HEAD"));
    $diff = (string) shell_exec("{$git} diff HEAD -- app");

    return $diff === '' ? ['code' => $head] : ['code' => "{$head}+uncommitted", 'uncommitted_app_sha256' => hash('sha256', $diff)];
};

/**
 * The ruling, the run, the output and the edge for an id; for an edge-rulings.json section ruling
 * without a section id, the run's section of that type with the edge nearest the cut heard.
 *
 * @return array{0: array<string, mixed>, 1: int, 2: string, 3: string, 4: float}
 */
$resolve = static function (string $id) use ($edgeRulings, $key, $joined): array {
    if (preg_match('/^guard-\d{8}:(\d+)-s(\d+)-(start|end)$/', $id, $guard) === 1) {
        // The cut heard is the one the planner gives, filled in once it has planned.
        return [['id' => $id, 'source' => 'gate, not listened', 'run' => (int) $guard[1], 'output' => 'section',
            'section_id' => (int) $guard[2], 'section_type' => null, 'title' => null, 'edge' => $guard[3], 'heard' => null,
            'answer' => null, 'expect' => 'keep', 'ruled_time' => null,
            'note' => 'Not an operator ruling: a gate found a candidate rule moving this edge, which must stay.'],
            (int) $guard[1], $guard[2], $guard[3], 0.0];
    }

    if (! $edgeRulings->has($id)) {
        [, $runId, $which] = explode('-', $id, 3);

        return [$key[$id] + ['ruled_cut' => (float) $joined[$id]['cut']], (int) $runId, $which, 'end', (float) $joined[$id]['cut']];
    }

    $ruling = $edgeRulings[$id];
    $which = $ruling['output'] === 'sermon' ? 'sermon' : (string) $ruling['section_id'];

    if ($ruling['output'] === 'section' && $ruling['section_id'] === null) {
        $column = $ruling['edge'] === 'start' ? 'start_time' : 'end_time';
        $section = ServiceSection::query()->where('media_processing_log_id', $ruling['run'])
            ->when($ruling['section_type'], fn ($query, $type) => $query->where('section_type', $type))
            ->get()->sortBy(fn (ServiceSection $s) => abs((float) $s->{$column} - $ruling['heard']))->first()
            ?? throw new RuntimeException("{$id}: no section to rule on");
        $which = (string) $section->id;
        $ruling['section_id'] = $section->id;
    }

    // Re-detection re-syncs sections by order, so an id can come to hold another item (1012's
    // §1290 was the short talk the operator heard and is now the opening prayer). A ruling that
    // names its item follows the title.
    if ($ruling['output'] === 'section' && preg_match('/^(.+) (?:opens|ends) \(/u', (string) $ruling['title'], $named) === 1) {
        $title = mb_strtolower(trim($named[1]));
        $sections = ServiceSection::query()->where('media_processing_log_id', $ruling['run'])->get();
        if (mb_strtolower(trim((string) $sections->firstWhere('id', $ruling['section_id'])?->title)) !== $title) {
            $matches = $sections->filter(fn (ServiceSection $s): bool => mb_strtolower(trim((string) $s->title)) === $title);
            if ($matches->count() !== 1) {
                throw new RuntimeException("{$id}: §{$ruling['section_id']} no longer holds “{$named[1]}”, and {$matches->count()} sections do");
            }
            fwrite(STDERR, "REKEYED {$id}: §{$ruling['section_id']} → §{$matches->first()->id} (“{$named[1]}”)\n");
            $ruling['section_id'] = $matches->first()->id;
            $which = (string) $ruling['section_id'];
        }
    }

    return [$ruling, (int) $ruling['run'], $which, $ruling['edge'], (float) $ruling['heard']];
};

foreach ($ids as $id) {
    $windowRecorder->edges = [];
    [$ruling, $runId, $which, $edge, $ruledCut] = $resolve($id);
    if (in_array('--review-only', $argv, true)) {
        $log = MediaProcessingLog::findOrFail($runId);
        $review = app(CutReviewEvidence::class)->recorded($log, $which === 'sermon' ? null : (int) $which);
        $review['edge'] = $edge;
        $review['recorded_edge'] = $edge === 'start' ? $review['segments'][0]['start_time'] : $review['segments'][array_key_last($review['segments'])]['end_time'];
        $review['previously_heard'] = $ruling['heard'] ?? $ruledCut;
        file_put_contents($outDir.'/'.str_replace(':', '-', $id).'.json', json_encode($review, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION));

        continue;
    }
    // With autocommit off, any read since the last plan holds an implicit transaction PDO reports as active.
    $connection->getPdo()->exec('ROLLBACK');
    DB::beginTransaction();
    try {
        $log = MediaProcessingLog::findOrFail($runId);
        $live = $cutFor($log, $which, $edge, $ruling['part'] ?? null);
    } catch (Throwable $exception) {
        if (! $current) {
            throw $exception;
        }
        fwrite(STDERR, "UNASSESSABLE {$id}: {$exception->getMessage()}\n");

        continue;
    } finally {
        DB::rollBack();
        $connection->getPdo()->exec('ROLLBACK');
    }
    if (str_starts_with($id, 'guard-') && $live['cut'] !== null) {
        $ruling['heard'] = $ruledCut = $live['cut'];
    }

    if ($current && ($live['cut'] === null || $ruling['expect'] === null)) {
        fwrite(STDERR, "UNASSESSABLE {$id}: no executable cut or no ruled expectation\n");

        continue;
    }

    $log = MediaProcessingLog::findOrFail((int) $runId);
    $metadata = $log->processing_metadata?->toArray() ?? [];
    $files = [];
    $keepArtifacts = [];
    $hasDeadPicture = false;

    foreach (ServiceArtifactStorage::recordedFor($log) as $entry) {
        // The planner needs the two level series and the track reference, never the FLAC bytes.
        if ($entry['kind'] === 'audio' || preg_match('/^song-end-stems-[a-f0-9]{64}-instruments$/D', $entry['kind'])) {
            $keepArtifacts[$entry['path']] = true;

            continue;
        }
        $songMeasurement = $entry['kind'] === SustainedNotes::ARTIFACT_KIND || preg_match('/^song-end-stems-[a-f0-9]{64}$/D', $entry['kind']);
        if (! $songMeasurement && $entry['kind'] !== DeadFeedExcision::ARTIFACT_KIND && ! preg_match('/^(edge-(words|sentence)|sermon-song-introduction)-/', $entry['kind'])) {
            continue;
        }
        $raw = rescue(fn () => Storage::disk($entry['disk'])->get($entry['path']), null, false);
        if (is_string($raw)) {
            $files[] = ['disk' => $entry['disk'], 'path' => $entry['path'], 'content' => $raw];
            $keepArtifacts[$entry['path']] = true;
            $hasDeadPicture = $hasDeadPicture || $entry['kind'] === DeadFeedExcision::ARTIFACT_KIND;
        }
    }
    $metadata[ServiceArtifactStorage::METADATA_KEY] = array_values(array_filter(
        $metadata[ServiceArtifactStorage::METADATA_KEY] ?? [],
        static fn ($entry) => is_array($entry) && isset($keepArtifacts[$entry['path'] ?? '']),
    ));

    foreach ([$metadata['service_transcript_path'] ?? null, $log->audio_timeline_path] as $path) {
        if (is_string($path) && $path !== '') {
            $files[] = ['disk' => ServiceArtifactDisk::for($path), 'path' => $path, 'content' => Storage::disk(ServiceArtifactDisk::for($path))->get($path)];
        }
    }

    $sections = ServiceSection::query()->where('media_processing_log_id', $log->id)->orderBy('start_time')->orderBy('id')->get();

    if ($which === 'sermon') {
        $selected = $metadata['sermon_composition']['selected_section_ids'] ?? [];
        $spans = $sections->whereIn('id', $selected)->map(static fn (ServiceSection $s): array => ['start_time' => (float) $s->start_time, 'end_time' => (float) $s->end_time])->values()->all();
        $introduction = app(SermonSongIntroductionCheck::class);
        if ($introduction->songStart($log, $spans) !== null && $introduction->read($log, $spans) === null) {
            fwrite(STDERR, "WARNING {$id}: a song follows the sermon, but the live run has no banked introduction answer (K16); this fixture will fail on missing evidence unless it carries a song_introduction block.\n");
        }
    }
    // Include every live segment and selected section, including Bible readings. An outer
    // ruling must also reproduce the plan's internal cuts after sparse RMS capture.
    $edges = [$ruledCut, ...$windowRecorder->edges,
        ...array_column($live['segments'], 'start_time'), ...array_column($live['segments'], 'end_time')];
    $ranges = [];
    foreach ($sections as $section) {
        $isTarget = $which === 'sermon'
            ? ($section->section_type->value === 'sermon' || in_array($section->id, $selected, true))
            : $section->id === (int) $which;
        if ($songReplay || $isTarget) {
            // Dead-feed splits depend on continuous levels throughout a selected section.
            $ranges[] = [(float) $section->start_time - $windowSeconds, (float) $section->end_time + $windowSeconds];
        }
        foreach ([(float) $section->start_time, (float) $section->end_time] as $edge) {
            if ($isTarget || abs($edge - $ruledCut) <= 120.0) {
                $edges[] = $edge;
            }
        }
    }

    $levels = $windowRecorder->levels($log) ?? throw new RuntimeException('The captured plan has no RMS evidence.');
    $threshold = $levels['threshold'];
    $samples = [];
    foreach ($levels['samples'] as $sample) {
        if (array_any($ranges, static fn (array $range): bool => $sample['time'] >= $range[0] && $sample['time'] <= $range[1])) {
            $samples[] = [$sample['time'], is_finite($sample['rms']) ? $sample['rms'] : -999.0];

            continue;
        }
        foreach ($edges as $edge) {
            if (abs($sample['time'] - $edge) <= $windowSeconds) {
                // Rounding either input can change the pause and invalidate the decode's exact key.
                $samples[] = [$sample['time'], is_finite($sample['rms']) ? $sample['rms'] : -999.0];
                break;
            }
        }
    }

    $fixture = [
        'id' => $id,
        'ruling' => $ruling,
        // A ruling the live cut already meets is checked; only a cut that fails it is held as open.
        'open_defect' => $current && $ruling['expect'] !== 'keep' && ($live['cut'] === null || ! RuledEndingsTestCase::cutMeetsRuling($ruling, $live['cut'])),
        'live' => $live + $capturedCode(),
        // Rulings made by this date heard cuts this data can reproduce; later ones may not.
        'captured_on' => now()->toDateString(),
        'config' => $config,
        'run' => [
            'id' => $log->id,
            'processing_id' => $log->processing_id,
            'processing_type' => $log->processing_type->value,
            'source_identity' => app(DeadFeedExcision::class)->sourceIdentity($log),
            'status' => $log->status->value,
            'duration' => (float) $log->duration,
            'extracted_date' => $log->extracted_date?->toDateString(),
            'extracted_service' => $log->extracted_service?->value,
            'audio_timeline_path' => $log->audio_timeline_path,
            'rms_log_path' => $log->rms_log_path,
            'processing_metadata' => array_diff_key($metadata, array_flip($dropMetadata)),
        ],
        // A section's own transcript copy and AI notes are not read by the planner (the transcript file is).
        'sections' => $sections->map(function (ServiceSection $s) use ($sectionColumns): array {
            $row = collect($sectionColumns)->mapWithKeys(fn ($c) => [$c => $s->getRawOriginal($c)])->all();
            $meta = json_decode((string) $row['metadata'], true) ?? [];
            unset($meta['transcript'], $meta['ai_notes']);
            $row['metadata'] = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            return $row;
        })->all(),
        // The service's songs by title: a linking sentence that names another of them announces a song (1096).
        'service_songs' => $serviceSongs($log, $sections),
        'rms' => ['disk' => ServiceArtifactDisk::for($log->rms_log_path), 'threshold' => $threshold, 'window_seconds' => $windowSeconds,
            'input_precision' => 'full', 'samples' => $samples,
            ...($hasDeadPicture ? ['raw_content' => Storage::disk(ServiceArtifactDisk::for($log->rms_log_path))->get($log->rms_log_path)] : [])],
        'files' => $files,
    ];

    if ($songReplay) {
        $track = storage_path("scratch/song-listening-20261223/tracks/{$runId}.json");
        $fixture['supplementary_notes'] = json_decode((string) file_get_contents($track), true, flags: JSON_THROW_ON_ERROR);
        $sections->loadMissing('churchServiceItem');
        $songIds = $sections->map(static fn (ServiceSection $section): ?int => $section->resolvedSongId())->filter();
        $fixture['service_songs']['songs'] = Song::query()->whereKey($songIds->merge(array_column($fixture['service_songs']['songs'], 'id'))->unique()->values()->all())
            ->get(['id', 'title', 'alternate_title', 'lyrics_plain'])->map->getAttributes()->all();
        $fixture['rms']['raw_content'] = Storage::disk(ServiceArtifactDisk::for($log->rms_log_path))->get($log->rms_log_path);
        $fixture['rms']['samples'] = [];
    }

    $json = json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    $fileName = str_replace(':', '-', $id);
    file_put_contents("{$outDir}/{$fileName}.json.gz", gzencode($json, 9));
    printf("%s live=%s %s %d KB\n", $id, $live['cut'] === null ? 'null' : number_format($live['cut'], 2), $live['reason'] ?? '-', strlen(gzencode($json, 9)) / 1024);
}
