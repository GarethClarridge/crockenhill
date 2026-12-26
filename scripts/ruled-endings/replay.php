<?php

declare(strict_types=1);

/**
 * Local development evidence only. Pass run IDs, redirect JSON lines to private scratch.
 * Example: vendor/bin/sail php scripts/ruled-endings/replay.php 1227 977
 * Pass --shared first to compare the integrated song rules with a repeated baseline.
 * Optional --tracks=relative/path/within/storage/scratch supplies the
 * investigation's measured note tracks (<run>.json). Their source binding is unverified.
 * Compare only identical manifests. No audio is rendered and no listening is inferred.
 */

use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\AgreedSpeech;
use App\Services\ChurchService\SongMusicEdit;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Media\Audio\SustainedNotesTrack;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\CodeRevision;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenAI\Laravel\Facades\OpenAI;
use Tests\Support\EdgeEvidenceProbe;
use Tests\Support\EdgeReplayReport;
use Tests\Support\FrozenEdgeReads;
use Tests\Support\MusicalBoundaryCandidate;
use Tests\Support\RuledEndingPlanSnapshots;
use Tests\Support\SongOwnershipCandidate;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local')) {
    throw new RuntimeException('Local replay only');
}
$ids = array_slice($argv, 1);
$shared = ($ids[0] ?? '') === '--shared';
if ($shared) {
    array_shift($ids);
}
$tracks = null;
if (str_starts_with($ids[0] ?? '', '--tracks=')) {
    $root = realpath(storage_path('scratch'));
    $tracks = realpath($root.'/'.substr(array_shift($ids), 9));
    if (! $root || ! $tracks || ! is_dir($tracks) || ! str_starts_with($tracks, $root.'/')) {
        throw new InvalidArgumentException('Expected a private scratch directory');
    }
}
if (! $ids || array_any($ids, static fn (string $id): bool => ! preg_match('/^[1-9][0-9]*$/D', $id))) {
    throw new InvalidArgumentException('Pass positive run IDs');
}

config(['cache.default' => 'array', 'media-processing.evidence_song_edges' => false]);
Http::preventStrayRequests();
OpenAI::fake([]);
Process::preventStrayProcesses();
Bus::fake();
Queue::fake();
Notification::fake();
Mail::fake();
require __DIR__.'/ReadOnlyDisks.php';
$local = array_filter(config('filesystems.disks'), static fn (array $disk): bool => $disk['driver'] === 'local');
Storage::forgetDisk(array_keys(config('filesystems.disks')));
config(['filesystems.disks' => $local]);
$reads = new FrozenEdgeReads;
$guarded = guardEveryDisk(static function (string $disk, string $path, Closure $load) use (&$reads): string {
    return $reads->read($disk, $path, $load);
});
if (array_diff(array_keys($local), $guarded)) {
    throw new RuntimeException('Unguarded disk');
}
$connection = DB::connection();
$connection->setReconnector(static function (): never {
    throw new RuntimeException('Replay requires the same read-only session');
});
if ($connection->getPdo() !== $connection->getReadPdo()) {
    throw new RuntimeException('Split database reads');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

$revision = CodeRevision::current() ?? throw new RuntimeException('Unknown revision');
$hashes = [];
$variants = EdgeReplayReport::VARIANTS;
foreach ([...array_column($variants, 1), MusicalBoundaryCandidate::class, SongOwnershipCandidate::class, EdgeEvidenceProbe::class] as $class) {
    $hashes[$class] = hash_file('sha256', (new ReflectionClass($class))->getFileName());
}

if ($shared) {
    $hashes[SongMusicEdit::class] = hash_file('sha256', (new ReflectionClass(SongMusicEdit::class))->getFileName());
}
foreach (array_unique($ids) as $id) {
    $reads = new FrozenEdgeReads;
    DB::beginTransaction();
    try {
        $log = MediaProcessingLog::find((int) $id);
        if (! $log) {
            echo json_encode(['run' => $id, 'missing' => 'run'], JSON_THROW_ON_ERROR)."\n";

            continue;
        }
        $report = ['run' => $log->id, 'revision' => $revision, 'candidates' => $hashes, 'source_sha256' => $log->file_hash,
            'service' => [$log->extracted_date, $log->extracted_service], 'external_cost' => 0];
        if ($tracks !== null) {
            $path = $tracks.'/'.$id.'.json';
            if (! is_file($path) || is_link($path)) {
                echo json_encode(['run' => $id, 'missing' => 'track'], JSON_THROW_ON_ERROR)."\n";

                continue;
            }
            $raw = file_get_contents($path);
            $track = SustainedNotesTrack::fromArray(json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
            $report['supplementary_track_sha256'] = hash('sha256', $raw);
            $app->instance(SustainedNotes::class, new class($track, $log->id) extends SustainedNotes
            {
                public function __construct(private SustainedNotesTrack $track, private int $id) {}

                public function read(MediaProcessingLog $log): ?SustainedNotesTrack
                {
                    return $log->id === $this->id ? $this->track : null;
                }
            });
        }
        foreach (['baseline', 'repeat', ...($shared ? ['shared'] : array_keys($variants))] as $variant) {
            $started = microtime(true);
            $app->forgetScopedInstances();
            $combined = $variant === 'shared';
            config(['media-processing.evidence_song_edges' => $combined]);
            $music = [];
            $app->instance(SongMusicEdit::class, new SongMusicEdit($combined, static function (int $section, string $status) use (&$music): void {
                $music[] = ['section' => $section, 'status' => $status];
            }));
            foreach ($variants as $name => [$rule, $replacement]) {
                $app->singleton($rule, $variant === $name || ($combined && in_array($name, ['voice', 'search'], true)) ? $replacement : $rule);
            }
            $app->singleton(AgreedSpeech::class, $variant === 'baseline' ? EdgeEvidenceProbe::class : AgreedSpeech::class);
            $probe = $variant === 'baseline' ? app(AgreedSpeech::class) : null;
            $candidate = isset($variants[$variant]) ? app($variants[$variant][0]) : null;
            $evidence = new OutputEdgeEvidence($log->fresh());
            $sections = $evidence->sections();
            if ($variant === 'baseline') {
                $report['rows_sha256'] = hash('sha256', serialize([$log->getAttributes(),
                    $sections->map(static fn (ServiceSection $s): array => $s->getAttributes())->all(),
                    $evidence->serviceSongs()->map->getAttributes()->all()]));
                foreach ($sections as $section) {
                    $report['section_bounds'][$section->id] = ['start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time];
                    if ($answers = OutputEdgeAnswers::recordsOf($section)) {
                        $report['overrides'][$section->id] = array_map(static fn (array $a): float => $a['time'], $answers);
                    }
                }
            }
            $planner = app(CueSafeExtractionPlan::class);
            $plans = [];
            foreach ([...$sections->values()->all(), null] as $section) {
                $type = $section?->section_type;
                if ($section && ! in_array($type, [ServiceSectionType::Song, ServiceSectionType::ShortTalk, ServiceSectionType::BibleReading], true)) {
                    continue;
                }
                $key = $section ? 'section:'.$section->id : 'sermon';
                if ($variant === 'baseline') {
                    $probe->cuts = [];
                    $report['types'][$key] = $type?->value ?? 'sermon';
                }
                if ($candidate) {
                    $candidate->assessments = [];
                }
                $plan = [];
                try {
                    $plan = $section ? $planner->forSection($section, evidence: $evidence) : app(SermonExtractionPlanResolver::class)->resolve($log->fresh());
                    if (getenv('EDGE_REPLAY_AUDIT') === $key) {
                        $report['audit'][$variant][$key] = $plan['cue_edge_widening'] ?? [];
                    }
                    $plans[$key] = array_intersect_key($plan, array_flip(['segments', 'audio_voice_removal', 'audio_fade_out', 'audio_segments', 'fade_out', 'voice_removal']));
                    $plans[$key]['reason'] = $plan['metadata']['reason'] ?? null;
                } catch (OutputEdgeTimingsMissing $error) {
                    $plans[$key] = ['refused' => $error->getMessage(), 'window' => $error->window];
                }
                if ($probe && $section && ($coverage = $probe->coverage($log, $plan))) {
                    $report['coverage'][$key] = $coverage;
                }
                if ($candidate && $candidate->assessments) {
                    $report['assessments'][$variant][$key] = $candidate->assessments;
                }
                if ($variant === 'baseline' && $type === ServiceSectionType::Song) {
                    $ownership = SongOwnershipCandidate::window($evidence, $section);
                    $report['ownership'][$key] = $ownership;
                    if ($ownership['status'] === 'attributed') {
                        $report['attributed'][$key] = MusicalBoundaryCandidate::trace($evidence->sustainedNotes(), $evidence->timeline(), $evidence->levels(), $ownership['from'], $ownership['until'], isset($ownership['speech_onset']));
                    }
                    // Probe coverage only. Section bounds are not proof of musical ownership.
                    $report['music'][$key] = MusicalBoundaryCandidate::trace($evidence->sustainedNotes(), $evidence->timeline(), $evidence->levels(), (float) $section->start_time, (float) $section->end_time);
                }
            }
            if ($combined) {
                $report['assessments'][$variant] = ['music' => $music];
                foreach (['voice', 'search'] as $name) {
                    $report['assessments'][$variant][$name] = app($variants[$name][0])->assessments;
                }
            }
            $plans = RuledEndingPlanSnapshots::normalise($plans);
            if ($variant === 'baseline') {
                $report['baseline'] = $plans;
            } elseif ($variant === 'repeat') {
                if (RuledEndingPlanSnapshots::differences($report['baseline'], $plans)) {
                    throw new RuntimeException("Baseline did not repeat for run {$id}");
                }
            } else {
                $comparison = EdgeReplayReport::compare($report['baseline'], $plans);
                $report['comparison'][$variant] = $comparison;
                $report['changed_plans'][$variant] = array_intersect_key($plans, $comparison['changes']);
            }
            $report['seconds'][$variant] = microtime(true) - $started;
            unset($planner, $evidence, $sections, $candidate);
        }
        $report['reads'] = $reads->manifest();
        echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
    } finally {
        DB::rollBack();
        $app->forgetScopedInstances();
        gc_collect_cycles();
    }
}
