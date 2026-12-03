<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Enums\HistoricImportOperationState;
use App\Enums\SermonPublicationState;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\HistoricMedia\HistoricProcessingResultBundleImporter;
use App\Services\HistoricMedia\HistoricProcessingResultInventory;
use App\Services\HistoricMedia\ProductionSermonBinding;
use App\Services\Import\HistoricImportTargetFingerprint;
use App\Services\Import\ProductionCensusExporter;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

/**
 * The release rehearsal (audio-only plan §15.3 item 2, §14.5 item 4): each of the review's publication
 * blockers was proved at its own seam, binding, import or release. This drives one occasion of each
 * shape through the whole chain a production release takes, on a destination whose primary keys staging
 * never used, and reads the public surfaces at every stage:
 *
 *   staging run → graph → bundle → production census → binding → operation-owned import →
 *   signed release → redirect rollback → retried release
 *
 * The church-service half of convergence (Bundle B: items and order of service) is not exercised; its
 * own tests cover it, and nothing it writes is a public sermon surface.
 */
class HistoricAudioReleaseRehearsalTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private const SigningKey = 'rehearsal-key';

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = storage_path('scratch/release-rehearsal-test-'.bin2hex(random_bytes(8)));
        mkdir($this->folder, 0700, true);
        // Real local disks in this test's own folder: the census and the release read each disk's configured
        // root, which a faked disk does not honour.
        foreach (['production' => 'production', 'historic_staging' => 'staging', 'historic_quarantine' => 'quarantine'] as $disk => $root) {
            mkdir("{$this->folder}/{$root}", 0700, true);
            Config::set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => "{$this->folder}/{$root}", 'throw' => false]);
            Storage::forgetDisk($disk);
        }
        Config::set([
            'church.services.public_from' => '2000-01-01',
            'media-processing.storage.sermon_disk' => 'production',
            'media-processing.storage.transcript_disk' => 'production',
            'thumbnail-generation.storage.disk' => 'production',
            'media-processing.storage.historic_staging_disk' => 'historic_staging',
            'media-processing.storage.historic_quarantine_disk' => 'historic_quarantine',
            'media-processing.historic_import.evidence_signing_key' => self::SigningKey,
            'podcast.cache.enabled' => false,
        ]);
        Cache::flush();
        Bus::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    /**
     * 233/235 (plan §13.3): production holds both rows. After the bound import and release, 235 is the
     * sermon with its new recording at its own address, and 233 is the partner talk at its own, linked to
     * its section. The feed keeps 235's GUID and gives the MP3's own length.
     */
    #[Test]
    public function a_partner_talk_and_its_sermon_keep_their_identities_through_release(): void
    {
        [$graph, $sectionKey] = $this->stagingRun(
            sermon: ['slug' => 'local-main-address', 'duration' => 1800.0, 'audio_duration' => 1771.5, 'audio_file_path' => 'approved.mp3'],
            partner: ['slug' => 'partner-talk-address', 'content_type' => 'sermon', 'audio_file_path' => 'partner.mp3'],
        );
        $partner = $this->productionSermon(9233, 'partner-talk-address', 'old-partner.mp3', 'old partner audio');
        $main = $this->productionSermon(9235, 'production-main-address', 'old-main.mp3', 'old main audio');
        $before = [$main->id => $this->surfaces($main), $partner->id => $this->surfaces($partner)];
        $this->assertSame(200, $before[$main->id]['page']);

        $runAudioPath = str_repeat('recording-', 11).'.mp3';
        $graph['run']['audio_file_path'] = $runAudioPath;
        $bound = $this->bindTo($graph, [
            'approved.mp3' => ['approved audio', 'audio', ['publication:approved-run:main:sermon:audio_file_path']],
            'partner.mp3' => ['approved partner audio', 'audio', ["publication:{$sectionKey}:sermon:audio_file_path", "section:{$sectionKey}:extracted_audio_path"]],
            $runAudioPath => ['service audio', 'audio', ['run_audio_file_path']],
        ], ['target_sermon_id' => $main->id, 'section_targets' => [$sectionKey => $partner->id]]);
        $operation = $this->operationFor($bound);
        $run = $this->import($bound, $operation);
        $this->assertLessThanOrEqual(255, strlen((string) $run->audio_file_path));

        $afterImport = $this->surfaces($main->fresh());
        $this->assertSame([9235, 9233], [$run->sermon_id, ServiceSection::query()->where('media_processing_log_id', $run->id)->whereNotNull('published_sermon_id')->value('published_sermon_id')]);

        $this->release($operation, [$main->id, $partner->id]);

        $main->refresh();
        $partner->refresh();
        $this->assertSame(['production-main-address', 'partner-talk-address'], [$main->slug, $partner->slug], 'both addresses survive');
        $this->assertSame([SermonPublicationState::Published, SermonPublicationState::Published], [$main->publication_state, $partner->publication_state]);
        $this->assertSame('approved audio', Storage::disk('production')->get((string) $main->audio_file_path));
        $this->assertSame('approved partner audio', Storage::disk('production')->get((string) $partner->audio_file_path));
        $this->assertSame('old main audio', Storage::disk('production')->get('old-main.mp3'), 'the replaced bytes are kept');

        $released = $this->surfaces($main);
        $this->assertSame(200, $released['page']);
        $this->assertSame(200, $released['api']);
        $this->assertTrue($released['in_feed'], 'the feed keeps the GUID sermon-9235');
        $this->assertSame('00:29:31', $released['itunes_duration'], "the MP3's own length, not the video's 00:30:00");
        $this->assertTrue($released['in_sitemap']);
        $this->assertSame(200, $this->surfaces($partner)['page']);

        $this->recordStages('233-235', ['before' => $before[$main->id], 'after_import' => $afterImport, 'after_release' => $released]);
    }

    /**
     * An ordered join (blocker 2): the run absorbed its second part. The mapping names that production row,
     * the import records it, and release may redirect exactly that pair. Rollback restores it and a retried
     * release leaves it restored (finding 11).
     */
    #[Test]
    public function an_absorbed_part_redirects_until_rolled_back_and_a_retry_keeps_it_restored(): void
    {
        [$graph] = $this->stagingRun(
            sermon: ['slug' => 'local-join-address', 'audio_file_path' => 'joined.mp3'],
            runMetadata: ['sermon_binding' => ['main_sermon_id' => 1, 'absorbed_sermon_ids' => [2], 'linked_section_sermon_ids' => [], 'rule' => 'ordered_join']],
        );
        $survivor = $this->productionSermon(9142, 'part-one-address', 'old-part-one.mp3', 'old part one audio');
        $absorbed = $this->productionSermon(9143, 'part-two-address', 'old-part-two.mp3', 'old part two audio');
        $before = $this->surfaces($absorbed);
        $this->assertSame(200, $before['page']);

        $bound = $this->bindTo($graph, ['joined.mp3' => ['joined audio', 'audio', ['publication:main:audio_file_path']]], [
            'target_sermon_id' => $survivor->id, 'absorbed_targets' => [$absorbed->id],
        ]);
        $operation = $this->operationFor($bound);
        $this->import($bound, $operation);

        $this->assertSame(200, $this->surfaces($absorbed->fresh())['page'], 'import absorbs nothing; release does');

        $path = $this->release($operation, [$survivor->id], [['from_sermon_id' => $absorbed->id, 'to_sermon_id' => $survivor->id]]);

        $released = $this->surfaces($absorbed->fresh());
        $this->assertSame(302, $released['page']);
        $this->assertFalse($released['in_feed']);
        $this->assertFalse($released['in_sitemap']);
        $this->assertTrue($this->surfaces($survivor->fresh())['in_feed']);

        $this->artisan('historic-import:roll-back-sermon-redirects', ['operation' => $operation->operation_id, 'batch' => 'rehearsal'])->assertSuccessful();
        $rolledBack = $this->surfaces($absorbed->fresh());
        $this->assertSame([200, true, true], [$rolledBack['page'], $rolledBack['in_feed'], $rolledBack['in_sitemap']]);
        $this->assertSame('old part two audio', Storage::disk('production')->get('old-part-two.mp3'));

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();
        $this->assertSame(1, $operation->artifacts()->where('artifact_key', 'release-batch-rehearsal')->count());
        $retried = $this->surfaces($absorbed->fresh());
        $this->assertSame($rolledBack, $retried, 'a retried release leaves the restored part restored');
        $this->assertSame(200, $this->surfaces($survivor->fresh())['page']);

        $this->recordStages('absorbed-pair', ['before' => $before, 'after_release' => $released, 'after_rollback' => $rolledBack, 'after_retry' => $retried]);
    }

    /**
     * Blocker 1 (R2): a run that heard no recording opposite production audio it never judged. Binding refuses
     * it, so the incumbent's page, audio, feed entry and sitemap entry are exactly as they were.
     */
    #[Test]
    public function a_silent_source_never_reaches_a_playable_incumbent(): void
    {
        [$graph] = $this->stagingRun(
            sermon: ['slug' => 'local-silent-address', 'audio_file_path' => null, 'recording_availability' => 'no_recording'],
            runMetadata: ['historic_import' => ['sources' => [['sha256' => hash('sha256', 'a different archive copy'), 'size' => 9]]]],
        );
        $incumbent = $this->productionSermon(9241, 'incumbent-address', 'incumbent.mp3', 'incumbent audio');
        $before = $this->surfaces($incumbent);

        $refusal = null;

        try {
            $this->bindTo($graph, [], ['target_sermon_id' => $incumbent->id]);
        } catch (RuntimeException $exception) {
            $refusal = $exception->getMessage();
        }

        $this->assertNotNull($refusal);
        $this->assertStringContainsString('playable production audio', $refusal);
        $this->assertSame($before, $this->surfaces($incumbent->fresh()));
        $this->assertSame('incumbent audio', Storage::disk('production')->get('incumbent.mp3'));

        $this->recordStages('silent-opposite-playable', ['before' => $before, 'after_refused_binding' => $this->surfaces($incumbent->fresh())]);
    }

    #[Test]
    public function a_talk_only_run_releases_into_its_explicit_section_target(): void
    {
        $artifactPath = 'service-transcripts/elam.json';
        [$graph, $sectionKey] = $this->stagingRun(null, [
            'slug' => 'elam-staging', 'content_type' => 'partner_update', 'audio_file_path' => 'partner.mp3',
        ], ['service_artifacts' => [['kind' => 'normalized', 'path' => $artifactPath]]]);
        $incumbent = $this->productionSermon(9493, 'elam-incumbent', 'old-elam.mp3', 'old Elam audio');
        $bound = $this->bindTo($graph, [
            'partner.mp3' => ['approved Elam audio', 'audio', [
                "publication:{$sectionKey}:partner_update:audio_file_path", "section:{$sectionKey}:extracted_audio_path",
            ]],
            $artifactPath => ['{}', 'transcript', ['service_artifact:normalized:'.hash('sha256', $artifactPath)]],
        ], ['target_sermon_id' => null, 'section_targets' => [$sectionKey => $incumbent->id]]);
        $operation = $this->operationFor($bound);
        $run = $this->import($bound, $operation);
        $this->assertNull($run->sermon_id);
        $this->assertSame($incumbent->id, $run->serviceSections()->sole()->published_sermon_id);
        $this->assertSame(
            'already_present',
            app(HistoricProcessingResultBundleImporter::class)->prepareService($bound, 0, $operation)->classification,
        );

        $this->release($operation, [$incumbent->id]);

        $incumbent->refresh();
        $this->assertSame('elam-incumbent', $incumbent->slug);
        $this->assertSame('partner_update', $incumbent->content_type->value);
        $this->assertSame('approved Elam audio', Storage::disk('production')->get((string) $incumbent->audio_file_path));
    }

    /**
     * A staging run and its graph, with the staging rows then removed, so nothing in the destination shares
     * a primary key with them.
     *
     * @param  array<string, mixed>|null  $sermon
     * @param  array<string, mixed>|null  $partner
     * @param  array<string, mixed>  $runMetadata
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function stagingRun(?array $sermon, ?array $partner = null, array $runMetadata = []): array
    {
        $common = [
            'date' => '2026-08-02', 'service' => 'morning', 'content_type' => 'sermon', 'reference' => null,
            'preacher' => 'Unknown', 'preacher_id' => null, 'video_file_path' => null,
            'transcript_file_path' => null, 'thumbnail_file_path' => null,
        ];
        $localMain = $sermon === null ? null : Sermon::factory()->create([...$common, 'title' => 'Approved local title', ...$sermon]);
        $localPartner = $partner === null ? null : Sermon::factory()->create([...$common, ...$partner]);
        $run = MediaProcessingLog::factory()->audio()->completed()->create([
            'processing_id' => 'approved-run', 'sermon_id' => $localMain?->id, 'file_hash' => str_repeat('e', 64),
            'audio_file_path' => null, 'video_file_path' => null, 'transcript_file_path' => null, 'church_service_id' => null,
            'processing_metadata' => ['service_artifacts' => [], ...$runMetadata],
        ]);
        // A service recorded as sound: its sections are cut as audio only.
        $section = $localPartner === null ? null : ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_type' => 'short_talk', 'section_order' => 1,
            'published_sermon_id' => $localPartner->id, 'needs_manual_review' => false, 'source_segment_ids' => [],
            'output_media_kind' => 'audio', 'extracted_audio_path' => 'partner.mp3', 'extracted_video_path' => null,
            'extracted_at' => now(), 'publication_status' => 'published', 'published_at' => now(),
        ]);
        $graph = app(HistoricProcessingResultInventory::class)->build($run);
        $sectionKey = $section === null ? null : (string) collect($graph['publications'])->whereNotNull('section_key')->value('section_key');

        $section?->deleteQuietly();
        $localPartner?->deleteQuietly();
        $localMain?->deleteQuietly();
        $run->deleteQuietly();

        return [$graph, $sectionKey];
    }

    private function productionSermon(int $id, string $slug, string $audioPath, string $audioBytes): Sermon
    {
        Storage::disk('production')->put($audioPath, $audioBytes);

        return Sermon::factory()->create([
            'id' => $id, 'slug' => $slug, 'date' => '2026-08-02', 'service' => 'morning', 'content_type' => 'sermon',
            'reference' => null, 'audio_file_path' => $audioPath, 'video_file_path' => null, 'transcript_file_path' => null,
            'thumbnail_file_path' => null, 'asset_disk' => 'production', 'duration' => 1500.0,
            'publication_state' => SermonPublicationState::Published,
        ]);
    }

    /**
     * The production census, the bundle with its staged assets, and the binding of one run to its targets.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, array{0: string, 1: string, 2: list<string>}>  $assets  staged path => [bytes, kind, roles]
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function bindTo(array $graph, array $assets, array $mapping): array
    {
        $manifest = [];

        foreach ($assets as $path => [$bytes, $kind, $roles]) {
            Storage::disk('historic_staging')->put($path, $bytes);
            $manifest[] = ['path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'kind' => $kind, 'roles' => $roles];
        }

        app(ProductionCensusExporter::class)->export($this->folder.'/census.jsonl', false);
        $bundle = app(HistoricProcessingResultBundle::class)->make(str_repeat('a', 64), ['version' => 1], [[
            'date' => '2026-08-02', 'service' => 'morning',
            'source_manifest_hash' => str_repeat('b', 64), 'evidence_set_hash' => str_repeat('c', 64),
            'pre_review_hash' => str_repeat('d', 64), 'media_graph' => $graph,
            'livestream_source_revision' => [], 'assets' => $manifest,
        ]]);

        return app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/census.jsonl', [
            ['processing_key' => 'approved-run', ...$mapping],
        ]);
    }

    /** @param array<string, mixed> $bound */
    private function operationFor(array $bound): HistoricImportOperation
    {
        return $this->createHistoricImportOperation(app(HistoricImportTargetFingerprint::class)->hash(), [
            'manifest_hashes' => ['audio_services' => $bound['bundle_hash']],
            'notification_mode' => 'external_disabled',
        ]);
    }

    /**
     * The operation-owned import that convergence runs for its media half, inside one transaction.
     *
     * @param  array<string, mixed>  $bound
     */
    private function import(array $bound, HistoricImportOperation $operation): MediaProcessingLog
    {
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound, 0, $operation);
        $this->assertSame('create', $plan->classification, $plan->reason);

        return DB::transaction(fn (): array => $importer->persistPreparedService($plan, $plan->planHash))['processing_log'];
    }

    /**
     * Close the operation and run a signed release of exactly these sermons, returning the authorisation's path.
     *
     * @param  list<int>  $sermonIds
     * @param  list<array{from_sermon_id: int, to_sermon_id: int}>  $redirects
     */
    private function release(HistoricImportOperation $operation, array $sermonIds, array $redirects = []): string
    {
        HistoricImportOperation::query()->whereKey($operation->id)->update(['state' => HistoricImportOperationState::Complete->value]);

        $authorisation = [
            'format' => 'crockenhill-historic-release-authorisation',
            'version' => 2,
            'authorisation_id' => 'release-rehearsal',
            'operation_id' => $operation->operation_id,
            'target_fingerprint' => $operation->target_fingerprint,
            'release_identifier' => config('app.release_identifier'),
            'expires_at' => now()->addHour()->toIso8601String(),
            'batch_key' => 'rehearsal',
            'sermon_ids' => $sermonIds,
            'song_video_ids' => [],
            'song_usage_report_ids' => [],
            'song_video_media' => [],
            'sermon_redirects' => $redirects,
            'declared_counts' => ['sermons' => count($sermonIds), 'song_videos' => 0, 'song_usage_reports' => 0],
            'roles' => ['release_owner' => 'operator', 'independent_verifier' => 'operator', 'rollback_owner' => 'operator'],
            'observation_ends_at' => now()->addWeek()->toIso8601String(),
            'signature' => ['algorithm' => 'hmac-sha256', 'key_id' => 'rehearsal', 'digest' => ''],
        ];
        $authorisation['signature']['digest'] = hash_hmac('sha256', CanonicalJson::encode(array_diff_key($authorisation, ['signature' => true])), self::SigningKey);
        $path = $this->folder.'/authorisation.json';
        file_put_contents($path, json_encode($authorisation, JSON_THROW_ON_ERROR));

        $exitCode = Artisan::call('historic-import:release-batch', ['authorisation' => $path]);
        $this->assertSame(0, $exitCode, Artisan::output());

        return $path;
    }

    /**
     * What the public sees of one sermon: its page, audio and API status, whether the morning feed carries
     * its GUID and with what duration, and whether the served sitemap lists its address.
     *
     * @return array{page: int, audio: int, api: int, in_feed: bool, itunes_duration: string|null, in_sitemap: bool}
     */
    private function surfaces(Sermon $sermon): array
    {
        Cache::flush();
        $feed = $this->get(route('podcast.feed', 'morning'))->assertOk()->getContent();
        $item = preg_match('#<item>(?:(?!</item>).)*?<guid isPermaLink="false">sermon-'.$sermon->id.'</guid>(?:(?!</item>).)*?</item>#s', (string) $feed, $match) === 1 ? $match[0] : null;
        $duration = $item !== null && preg_match('#<itunes:duration>([^<]+)</itunes:duration>#', $item, $durationMatch) === 1 ? $durationMatch[1] : null;
        $sitemap = (string) $this->get(route('sitemap'))->getContent();

        return [
            'page' => $this->get('/christ/talks/'.$sermon->date->format('Y/m').'/'.$sermon->slug)->getStatusCode(),
            'audio' => $this->get('/christ/talks/'.$sermon->slug.'/audio')->getStatusCode(),
            'api' => $this->get(route('api.sermons.show', $sermon->id))->getStatusCode(),
            'in_feed' => $item !== null,
            'itunes_duration' => $duration,
            'in_sitemap' => str_contains($sitemap, '/'.$sermon->slug.'<') || str_contains($sitemap, '/'.$sermon->slug.'"'),
        ];
    }

    /**
     * Keeps each case's stage-by-stage surfaces beside the test output, for the plan's evidence record.
     *
     * @param  array<string, array<string, mixed>>  $stages
     */
    private function recordStages(string $case, array $stages): void
    {
        $directory = storage_path('scratch/release-rehearsal');
        File::ensureDirectoryExists($directory);
        file_put_contents($directory."/{$case}.json", json_encode($stages, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    }
}
