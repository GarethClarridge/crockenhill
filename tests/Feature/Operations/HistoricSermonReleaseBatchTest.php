<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Actions\HoldSermonsSharingAudio;
use App\Enums\ChurchServiceSource;
use App\Enums\HistoricImportOperationState;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\HistoricImportOperation;
use App\Models\HistoricImportReleaseAsset;
use App\Models\HistoricImportReleaseAttempt;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\SermonRedirect;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongUsageReport;
use App\Models\SongVideo;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Import\HistoricImportTargetFingerprint;
use App\Services\Import\HistoricSermonPublicationService;
use App\Services\Public\PublicSongUsageService;
use App\Services\Public\SermonRepository;
use App\Services\Public\SitemapService;
use App\Services\Sermon\SermonExposurePolicy;
use App\Services\Sermon\SuspectRecordingHold;
use App\Sitemap\SermonSitemapPresenter;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

/**
 * The F29 release exercise: an approved item becomes public through its own
 * authority, without re-importing or changing provenance.
 */
class HistoricSermonReleaseBatchTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private const SigningKey = 'release-test-key';

    /** @var list<string> */
    private array $authorisationPaths = [];

    /** @var list<string> */
    private array $artifactRoots = [];

    protected function setUp(): void
    {
        parent::setUp();

        Config::set([
            'church.services.public_from' => '2000-01-01',
            'media-processing.storage.historic_quarantine_disk' => 'historic_quarantine',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.transcript_disk' => 'public',
            'thumbnail-generation.storage.disk' => 'public',
            'media-processing.historic_import.evidence_signing_key' => self::SigningKey,
            'podcast.cache.enabled' => false,
        ]);
        Storage::fake('historic_quarantine');
        Storage::fake('public');
        // Redis is shared across parallel workers; a warm public listing here
        // would otherwise be read by another worker's page test.
        Cache::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->authorisationPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        foreach ($this->artifactRoots as $root) {
            File::deleteDirectory($root);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_authorised_batch_publishes_its_exact_records_and_their_assets(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $songVideo = $this->quarantinedSongVideo($operation);
        $path = $this->authorisation($operation, [$sermon->id], [$songVideo->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->assertSuccessful();

        $sermon->refresh();
        $songVideo->refresh();

        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state);
        $this->assertSame('public', $sermon->asset_disk);
        $this->assertSame(SermonPublicationState::Published, $songVideo->publication_state);
        $this->assertSame($operation->id, $sermon->historic_import_operation_id);

        Storage::disk('public')->assertExists((string) $sermon->audio_file_path);
        Storage::disk('public')->assertExists((string) $sermon->transcript_file_path);
        Storage::disk('public')->assertExists($songVideo->video_file_path);

        $this->assertTrue(
            app(SermonRepository::class)->publicSermonQuery()->whereKey($sermon)->exists(),
        );

        foreach (['release_batch_started', 'sermon_released', 'song_video_released', 'release_batch_completed'] as $event) {
            $this->assertDatabaseHas('historic_import_journal_entries', [
                'historic_import_operation_id' => $operation->id,
                'event' => $event,
            ]);
        }

        $this->assertDatabaseHas('historic_import_artifacts', [
            'historic_import_operation_id' => $operation->id,
            'artifact_key' => 'release-batch-batch-one',
        ]);
    }

    /**
     * F61: the date-only hymn lane reaches the public occurrence union through the same signed
     * batch, and through nothing else. It owns no bytes, so this also proves a release whose
     * membership claims no destination still commits, journals and reports.
     */
    #[Test]
    public function an_authorised_batch_publishes_quarantined_song_usage_reports(): void
    {
        $operation = $this->completedOperation();
        $song = Song::factory()->create();
        $report = SongUsageReport::factory()->quarantined()->create([
            'song_id' => $song->id,
            'used_on' => '2007-06-17',
            'historic_import_operation_id' => $operation->id,
        ]);
        $publicUsage = app(PublicSongUsageService::class);

        $this->assertSame(0, $publicUsage->statsForSong($song)['usage_count']);

        $path = $this->authorisation($operation, [], [], songUsageReportIds: [$report->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('1 song usage reports')
            ->assertSuccessful();

        $this->assertSame(
            SermonPublicationState::Published,
            $report->refresh()->publication_state,
        );
        $this->assertSame(1, $publicUsage->statsForSong($song)['usage_count']);

        $this->assertDatabaseHas('historic_import_journal_entries', [
            'historic_import_operation_id' => $operation->id,
            'event' => 'song_usage_report_released',
        ]);
        $this->assertSame(0, HistoricImportReleaseAsset::query()->count());
    }

    /** F61: an unreleased report stays out of public history however the batch fails. */
    #[Test]
    public function an_unsigned_batch_leaves_song_usage_reports_quarantined(): void
    {
        $operation = $this->completedOperation();
        $song = Song::factory()->create();
        $report = SongUsageReport::factory()->quarantined()->create([
            'song_id' => $song->id,
            'historic_import_operation_id' => $operation->id,
        ]);
        $path = $this->authorisation($operation, [], [], sign: false, songUsageReportIds: [$report->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('signature is invalid')
            ->assertFailed();

        $this->assertSame(
            SermonPublicationState::Quarantined,
            $report->refresh()->publication_state,
        );
        $this->assertSame(0, app(PublicSongUsageService::class)->statsForSong($song)['usage_count']);
    }

    /**
     * The gate that makes release "separate": closeout, not the import approval.
     * An operation still mid-flight has not passed its exact audit or no-op
     * rerun, so nothing it produced may become public yet.
     */
    /**
     * Version 1 signs clip ids, not what each clip is. An audio clip released under it would
     * reach a page whose player was chosen from an unsigned column, so it is refused.
     */
    #[Test]
    public function a_first_version_authorisation_cannot_release_an_audio_clip(): void
    {
        $operation = $this->completedOperation();
        $clip = $this->quarantinedSongVideo($operation, MediaOutputKind::Audio);
        $path = $this->authorisation($operation, [], [$clip->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertFailed();

        $this->assertSame(SermonPublicationState::Quarantined, $clip->fresh()->publication_state);
    }

    #[Test]
    public function a_second_version_authorisation_signs_each_clips_kind_and_mime(): void
    {
        $operation = $this->completedOperation();
        $clip = $this->quarantinedSongVideo($operation, MediaOutputKind::Audio);

        $wrong = $this->authorisation($operation, [], [$clip->id], overrides: $this->secondVersion([
            'song_video_media' => [['id' => $clip->id, 'media_kind' => 'video', 'mime_type' => 'video/mp4']],
        ]));
        $this->artisan('historic-import:release-batch', ['authorisation' => $wrong])->assertFailed();
        $this->assertSame(SermonPublicationState::Quarantined, $clip->fresh()->publication_state);

        $right = $this->authorisation($operation, [], [$clip->id], overrides: $this->secondVersion([
            'authorisation_id' => 'release-2026-11-19',
            'song_video_media' => [['id' => $clip->id, 'media_kind' => 'audio', 'mime_type' => 'audio/mpeg']],
        ]));
        $this->artisan('historic-import:release-batch', ['authorisation' => $right])->assertSuccessful();
        $this->assertSame(SermonPublicationState::Published, $clip->fresh()->publication_state);
    }

    /**
     * The second side of a cassette joins the first as one service, so one public sermon stands
     * where two did. Every URL of the absorbed one leads to the survivor, its feed item goes, and
     * a rollback puts it back exactly as it was.
     */
    #[Test]
    public function an_absorbed_second_part_redirects_to_its_survivor_until_rolled_back(): void
    {
        $operation = $this->completedOperation();
        $survivor = $this->quarantinedSermon($operation);
        $absorbed = Sermon::factory()->create([
            'date' => '2026-01-04',
            'service' => SermonService::Evening,
            'slug' => 'side-b-continued',
            'publication_state' => SermonPublicationState::Published,
        ]);
        $this->provedAbsorbing($survivor, [$absorbed->id]);
        $path = $this->authorisation($operation, [$survivor->id], [], overrides: $this->secondVersion([
            'sermon_redirects' => [['from_sermon_id' => $absorbed->id, 'to_sermon_id' => $survivor->id]],
        ]));

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();

        $survivor->refresh();
        $this->assertSame(SermonPublicationState::Quarantined, $absorbed->fresh()->publication_state);
        $this->assertDatabaseHas('sermon_redirects', ['from_sermon_id' => $absorbed->id, 'to_sermon_id' => $survivor->id]);
        $this->assertFalse(app(SermonRepository::class)->publicSermonQuery()->whereKey($absorbed)->exists());
        $this->assertFalse(Sermon::query()->whereVisibleInSitemap()->whereKey($absorbed)->exists(), 'The sitemap drops the absorbed sermon.');

        // Temporary while the rollback window is open (review finding 11): a client that saw a 301 would keep it after rollback.
        $this->get('/christ/talks/2026/01/side-b-continued')
            ->assertStatus(302)->assertHeader('Cache-Control', 'no-store, private')
            ->assertRedirect(route('sermons.show.dated', ['year' => '2026', 'month' => '01', 'sermon' => $survivor->slug]));
        $this->get('/christ/talks/side-b-continued')->assertStatus(302)->assertRedirect(route('sermons.show', $survivor->slug));
        $this->get('/christ/talks/side-b-continued/audio')->assertStatus(302)->assertRedirect(route('sermons.audio', $survivor->slug));
        $this->get('/christ/talks/side-b-continued/transcript')->assertStatus(302)->assertRedirect(route('sermons.transcript', $survivor->slug));
        $this->get('/christ/talks/side-b-continued/thumbnail/card')->assertStatus(302);
        $this->get(route('api.sermons.show', $absorbed))->assertStatus(302)->assertRedirect(route('api.sermons.show', $survivor));
        $this->get(route('podcast.feed', 'evening'))->assertOk()->assertDontSee('sermon-'.$absorbed->id);

        $this->artisan('historic-import:roll-back-sermon-redirects', [
            'operation' => $operation->operation_id,
            'batch' => 'batch-one',
        ])->assertSuccessful();

        $this->assertSame(SermonPublicationState::Published, $absorbed->fresh()->publication_state);
        $this->assertNotNull(SermonRedirect::query()->sole()->rolled_back_at, 'the rollback is recorded, not erased');
        $this->get('/christ/talks/2026/01/side-b-continued')->assertOk();
    }

    /**
     * Review finding 11 (2026-11-23): rollback deleted the redirect, so retrying the completed batch found nothing
     * applied and absorbed the sermon again.
     */
    #[Test]
    public function a_retry_after_rollback_leaves_the_absorbed_sermon_restored(): void
    {
        [$operation, $survivor, $absorbed, $path] = $this->absorbingBatch();
        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();
        $this->artisan('historic-import:roll-back-sermon-redirects', ['operation' => $operation->operation_id, 'batch' => 'batch-one'])->assertSuccessful();

        // The command then refuses to overwrite its own release report, but only after the records were replayed.
        $this->artisan('historic-import:release-batch', ['authorisation' => $path]);

        $this->assertSame(SermonPublicationState::Published, $absorbed->fresh()->publication_state);
        $this->assertNotNull(SermonRedirect::query()->sole()->rolled_back_at);
        $this->get('/christ/talks/2026/01/side-b-continued')->assertOk();
        $this->assertSame(SermonPublicationState::Published, $survivor->fresh()->publication_state);
    }

    #[Test]
    public function a_later_batch_may_absorb_a_sermon_an_earlier_rollback_restored(): void
    {
        [$operation, , $absorbed, $path] = $this->absorbingBatch();
        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();
        $this->artisan('historic-import:roll-back-sermon-redirects', ['operation' => $operation->operation_id, 'batch' => 'batch-one'])->assertSuccessful();
        $recut = $this->quarantinedSermon($operation);
        $this->provedAbsorbing($recut, [$absorbed->id]);
        $second = $this->authorisation($operation, [$recut->id], [], overrides: $this->secondVersion([
            'authorisation_id' => 'release-2026-08-11',
            'batch_key' => 'batch-two',
            'sermon_redirects' => [['from_sermon_id' => $absorbed->id, 'to_sermon_id' => $recut->id]],
        ]));

        $this->artisan('historic-import:release-batch', ['authorisation' => $second])->assertSuccessful();

        $redirect = SermonRedirect::query()->sole();
        $this->assertSame([$recut->id, 'batch-two', null], [$redirect->to_sermon_id, $redirect->release_batch_key, $redirect->rolled_back_at]);
        $this->assertSame(SermonPublicationState::Quarantined, $absorbed->fresh()->publication_state);
    }

    #[Test]
    public function a_second_rollback_restores_nothing_further(): void
    {
        [$operation, , $absorbed, $path] = $this->absorbingBatch();
        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();
        $this->artisan('historic-import:roll-back-sermon-redirects', ['operation' => $operation->operation_id, 'batch' => 'batch-one'])->assertSuccessful();
        $absorbed->forceFill(['publication_state' => SermonPublicationState::Quarantined])->save();

        $this->artisan('historic-import:roll-back-sermon-redirects', ['operation' => $operation->operation_id, 'batch' => 'batch-one'])
            ->expectsOutput('Restored 0 absorbed sermon(s).')->assertSuccessful();

        $this->assertSame(SermonPublicationState::Quarantined, $absorbed->fresh()->publication_state, 'a later decision is not overwritten');
    }

    /**
     * Review finding 11: the served sitemap is a generated file, refreshed daily, so the query alone said nothing about
     * what crawlers were given. Release and rollback each regenerate it.
     */
    #[Test]
    public function the_served_sitemap_follows_the_release_and_its_rollback(): void
    {
        [$operation, $survivor, $absorbed, $path] = $this->absorbingBatch();
        $this->get(route('sitemap'))->assertOk()->assertSee('side-b-continued');

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();

        $this->get(route('sitemap'))->assertOk()->assertDontSee('side-b-continued')->assertSee($survivor->fresh()->slug);

        $this->artisan('historic-import:roll-back-sermon-redirects', ['operation' => $operation->operation_id, 'batch' => 'batch-one'])->assertSuccessful();

        $this->get(route('sitemap'))->assertOk()->assertSee('side-b-continued');
    }

    /**
     * IR9. Item 689 went public and its command still reported failure, because the sitemap is
     * written after the commit. A missing folder is used rather than a mode: tests may run as root,
     * which no mode stops.
     */
    #[Test]
    public function a_batch_is_refused_while_the_sitemap_cannot_be_written(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], []);
        $this->serveSitemapFrom(storage_path('framework/testing/no-such-folder/sitemap.xml'));

        $this->artisan('historic-import:release-batch', ['authorisation' => $path, '--dry-run' => true])
            ->expectsOutputToContain('sitemap')
            ->assertFailed();
        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('sitemap')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
        $this->assertSame(0, HistoricImportReleaseAttempt::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function serveSitemapFrom(string $filePath): void
    {
        $sitemap = Mockery::mock(SitemapService::class, [
            app(SermonExposurePolicy::class),
            app(SermonRepository::class),
            app(SermonSitemapPresenter::class),
        ])->makePartial();
        $sitemap->shouldReceive('getFilePath')->andReturn($filePath);
        $this->app->instance(SitemapService::class, $sitemap);
    }

    /** @return array{0: HistoricImportOperation, 1: Sermon, 2: Sermon, 3: string} */
    private function absorbingBatch(): array
    {
        $operation = $this->completedOperation();
        $survivor = $this->quarantinedSermon($operation);
        $absorbed = Sermon::factory()->create([
            'date' => '2026-01-04',
            'service' => SermonService::Evening,
            'slug' => 'side-b-continued',
            'publication_state' => SermonPublicationState::Published,
        ]);
        $this->provedAbsorbing($survivor, [$absorbed->id]);
        $path = $this->authorisation($operation, [$survivor->id], [], overrides: $this->secondVersion([
            'sermon_redirects' => [['from_sermon_id' => $absorbed->id, 'to_sermon_id' => $survivor->id]],
        ]));

        return [$operation, $survivor, $absorbed, $path];
    }

    #[Test]
    public function a_redirect_must_lead_from_a_published_sermon_outside_the_batch_to_one_inside_it(): void
    {
        $operation = $this->completedOperation();
        $survivor = $this->quarantinedSermon($operation);
        $outsider = Sermon::factory()->create(['publication_state' => SermonPublicationState::Published]);
        $quarantined = Sermon::factory()->create(['publication_state' => SermonPublicationState::Quarantined]);

        foreach ([
            'into a sermon outside the batch' => [$quarantined->id, $outsider->id],
            'from a sermon that is not public' => [$quarantined->id, $survivor->id],
            'from the survivor itself' => [$survivor->id, $survivor->id],
        ] as $case => [$from, $to]) {
            $path = $this->authorisation($operation, [$survivor->id], [], overrides: $this->secondVersion([
                'authorisation_id' => 'release-'.md5($case),
                'batch_key' => 'batch-'.md5($case),
                'sermon_redirects' => [['from_sermon_id' => $from, 'to_sermon_id' => $to]],
            ]));

            $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertFailed();
            $this->assertSame(SermonPublicationState::Quarantined, $survivor->fresh()->publication_state, $case);
            $this->assertSame(0, SermonRedirect::query()->count(), $case);
        }
    }

    /**
     * Review blocker 2: a correctly signed release could absorb any published sermon. The redirects
     * must now be exactly the pairs the import proved against the production census, which it
     * recorded on each survivor's replacement history.
     */
    #[Test]
    public function a_batch_redirects_exactly_the_absorbed_pairs_its_import_proved(): void
    {
        $operation = $this->completedOperation();
        $first = $this->quarantinedSermon($operation);
        $second = $this->quarantinedSermon($operation);
        $sideB = fn (string $slug): Sermon => Sermon::factory()->create([
            'date' => '2026-01-04', 'service' => SermonService::Morning, 'slug' => $slug,
            'publication_state' => SermonPublicationState::Published,
        ]);
        $firstB = $sideB('first-side-b');
        $secondB = $sideB('second-side-b');
        $partnerTalk = $sideB('partner-talk');
        $outsider = Sermon::factory()->create(['publication_state' => SermonPublicationState::Published]);
        $this->provedAbsorbing($first, [$firstB->id]);
        $this->provedAbsorbing($second, [$secondB->id]);
        $proved = [
            ['from_sermon_id' => $firstB->id, 'to_sermon_id' => $first->id],
            ['from_sermon_id' => $secondB->id, 'to_sermon_id' => $second->id],
        ];

        foreach ([
            'omitted' => [$proved[0]],
            'none at all' => [],
            'swapped between survivors' => [
                ['from_sermon_id' => $firstB->id, 'to_sermon_id' => $second->id],
                ['from_sermon_id' => $secondB->id, 'to_sermon_id' => $first->id],
            ],
            'an unrelated published sermon' => [...$proved, ['from_sermon_id' => $outsider->id, 'to_sermon_id' => $first->id]],
            'a partner talk the import bound as a section' => [...$proved, ['from_sermon_id' => $partnerTalk->id, 'to_sermon_id' => $second->id]],
        ] as $case => $redirects) {
            $path = $this->authorisation($operation, [$first->id, $second->id], [], overrides: $this->secondVersion([
                'authorisation_id' => 'release-'.md5($case),
                'batch_key' => 'batch-'.md5($case),
                'sermon_redirects' => $redirects,
            ]));

            $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertFailed();
            $this->assertSame(SermonPublicationState::Quarantined, $first->fresh()->publication_state, $case);
            $this->assertSame(SermonPublicationState::Published, $partnerTalk->fresh()->publication_state, $case);
            $this->assertSame(SermonPublicationState::Published, $outsider->fresh()->publication_state, $case);
            $this->assertSame(0, SermonRedirect::query()->count(), $case);
        }

        $path = $this->authorisation($operation, [$first->id, $second->id], [], overrides: $this->secondVersion([
            'authorisation_id' => 'release-exact', 'batch_key' => 'batch-exact',
            'sermon_redirects' => array_reverse($proved),
        ]));
        $this->artisan('historic-import:release-batch', ['authorisation' => $path])->assertSuccessful();
        $this->assertSame(2, SermonRedirect::query()->count(), 'The proved pairs apply in any order.');
    }

    /**
     * What the import records on a bound survivor: the census rows its run absorbed.
     *
     * @param  list<int>  $absorbedIds
     */
    private function provedAbsorbing(Sermon $survivor, array $absorbedIds): void
    {
        $survivor->forceFill(['media_replacement_history' => [
            ['processing_key' => 'earlier-run', 'absorbed_sermon_ids' => []],
            ['processing_key' => 'approved-run', 'absorbed_sermon_ids' => $absorbedIds],
        ]])->saveQuietly();
    }

    #[Test]
    public function a_batch_is_refused_until_its_operation_passes_exact_closeout(): void
    {
        $operation = $this->completedOperation(HistoricImportOperationState::CloseoutRequired);
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('exact closeout')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    /**
     * REV-D2's third tier. "Existence widens" put identity-corroborated email evidence into the
     * service graph unattended and left it unreviewed; the same decision requires that a service
     * carrying such evidence is not release-eligible, or the evidence tier would have become a
     * route to publication.
     */
    #[Test]
    public function a_batch_is_refused_while_a_service_carries_unfinalised_email_evidence(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);

        ChurchService::factory()->create([
            'date' => $sermon->date->toDateString(),
            'service' => $sermon->service,
            'needs_review' => true,
            'import_metadata' => [
                'email_evidence' => ['message-1|morning:2026-01-04' => ['finalised' => false]],
            ],
        ])->sourceRecords()->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-1|morning:2026-01-04',
            'revision_hash' => str_repeat('a', 64),
            'input_hash' => str_repeat('b', 64),
            'processing_fingerprint' => ['format' => 'email-plan', 'version' => 1],
            'captured_at' => now(),
        ]);

        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            // One expectation, not two: each consumes the matching line, and the refusal names
            // the offending services on the same line as its reason.
            ->expectsOutputToContain('unreviewed, unfinalised email evidence: 2026-01-04 morning.')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    #[Test]
    public function a_batch_is_refused_when_its_signature_does_not_verify(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], sign: false);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('signature is invalid')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    #[Test]
    public function a_batch_is_refused_after_its_authorisation_expires(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], overrides: [
            'expires_at' => now()->subMinute()->toIso8601String(),
            'observation_ends_at' => now()->addDay()->toIso8601String(),
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('has expired')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    #[Test]
    public function a_batch_is_refused_when_it_names_a_record_from_another_operation(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $foreign = $this->quarantinedSermon($this->completedOperation());
        $path = $this->authorisation($operation, [$sermon->id, $foreign->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('membership is not exact')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
        $this->assertQuarantineIntact($foreign);
    }

    /**
     * The counts are a second, independent statement of the same fact, so a
     * truncated id list cannot silently release a smaller batch than the one
     * that was signed. This matters more under D10, not less: with one operator
     * and no second reader, a machine check that the artifact disagrees with
     * itself is the only thing standing between a truncated file and a release.
     */
    #[Test]
    public function a_batch_is_refused_when_its_declared_counts_disagree_with_its_ids(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], overrides: [
            'declared_counts' => ['sermons' => 2, 'song_videos' => 0],
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('declared counts')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    #[Test]
    public function a_batch_is_refused_when_it_authorises_a_different_deployed_release(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], overrides: [
            'release_identifier' => 'some-other-release',
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('deployed release')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    /**
     * Rollback ownership that lapses with the authorisation is not rollback
     * ownership; §F.6 requires the observation period to outlive the batch.
     */
    #[Test]
    public function a_batch_is_refused_when_its_observation_window_ends_with_the_authorisation(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], overrides: [
            'observation_ends_at' => now()->addHour()->toIso8601String(),
            'expires_at' => now()->addHour()->toIso8601String(),
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('observation window')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    /**
     * One missing byte aborts the whole batch. A half-released batch would put
     * public rows in front of assets that never arrived, which is the failure
     * F29 exists to prevent.
     *
     * HIR7 changed what "aborts" leaves behind. The batch used to delete by path
     * on failure, and that delete is the defect: at a final public path, the
     * bytes it removes may be a concurrent winner's. So an object this attempt
     * created and could not publish is **retained** and recorded `orphaned` for
     * a human to reconcile. What still has to hold — and is what F29 is actually
     * about — is that no record became public and every one stayed quarantined,
     * so nothing at that path is reachable.
     */
    #[Test]
    public function a_missing_quarantined_asset_leaves_the_whole_batch_unreleased(): void
    {
        $operation = $this->completedOperation();
        $intact = $this->quarantinedSermon($operation);
        $damaged = $this->quarantinedSermon($operation);
        Storage::disk('historic_quarantine')->delete((string) $damaged->audio_file_path);
        $path = $this->authorisation($operation, [$intact->id, $damaged->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('missing or unsafe')
            ->assertFailed();

        $this->assertQuarantineIntact($intact);
        $this->assertQuarantineIntact($damaged);
        $this->get(route('sermons.audio', $intact))->assertNotFound();

        $attempt = HistoricImportReleaseAttempt::query()->sole();
        $this->assertSame(HistoricImportReleaseAttempt::StateOrphaned, $attempt->state);
        $this->assertSame(
            [HistoricImportReleaseAsset::StateOrphaned, HistoricImportReleaseAsset::StateOrphaned],
            $attempt->assets()
                ->where('record_id', $intact->id)
                ->orderBy('destination_path')
                ->pluck('state')
                ->all(),
            'The bytes this attempt created are retained under an explicit orphan record, never deleted.',
        );
        $this->assertSame(
            0,
            $attempt->assets()->where('record_id', $damaged->id)->whereNotNull('published_at')->count(),
        );
    }

    /**
     * P8-Q16 gap 3. Release checked signature, operation state, ownership,
     * quarantine, disks and hashes and never asked whether the content was held
     * for review, so a flag an operator raised did not hold anything back.
     *
     * The hold is raised *after* the authorisation is signed on purpose: that is
     * the exact sequence the 2026-09-09 review asked for, and the one a signed
     * batch makes possible.
     */
    #[Test]
    public function a_hold_raised_after_signing_refuses_the_batch(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->holdSection($sermon, ServiceSectionType::Sermon, [
            ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK,
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('held for manual review')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    /**
     * W19 (11-27): a wrong-recording check holds a sermon for the operator. Until 11-27 the hold only
     * set the review flag, and no release step read it, so a sermon found sharing another sermon's
     * audio (347, recorded over 201's tape) would still have been released.
     */
    #[Test]
    public function an_unreviewed_wrong_recording_hold_refuses_the_batch(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], []);

        app(SuspectRecordingHold::class)->raise($sermon, HoldSermonsSharingAudio::CHECK, ['key' => '201', 'partners' => [201]]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain("Sermon {$sermon->id} may hold the wrong recording")
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    #[Test]
    public function a_wrong_recording_hold_the_operator_has_reviewed_does_not_refuse_the_batch(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], []);

        app(SuspectRecordingHold::class)->raise($sermon, HoldSermonsSharingAudio::CHECK, ['key' => '201', 'partners' => [201]]);
        $hold = app(SuspectRecordingHold::class);
        $hold->acknowledge($sermon, 1, $hold->evidence($sermon));
        $sermon->refresh();

        $this->artisan('historic-import:release-batch', ['authorisation' => $path, '--dry-run' => true])
            ->doesntExpectOutputToContain('may hold the wrong recording')
            ->assertSuccessful();
    }

    /**
     * The run-1040 shape: the sermon's own section is clean, and the minutes it
     * is missing sit inside an over-long "song" that is held. §1511 and §2486
     * are published today precisely because release only ever looked at the
     * record in front of it.
     */
    #[Test]
    public function a_song_section_that_questions_the_sermon_span_refuses_the_batch(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);

        $this->holdSection($sermon, ServiceSectionType::Song, [
            ServiceStructureValidator::FLAG_MACRO_SECTION,
        ]);

        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('questions the sermon span')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    /**
     * The other half of that rule, and the reason it is a rule rather than a
     * reflex: a hymn whose title marker did not match cannot move a sermon
     * boundary. A gate wide enough to refuse this batch would be routed around,
     * and a gate that is routed around enforces nothing.
     */
    #[Test]
    public function a_hold_that_cannot_move_the_sermon_still_releases_it(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);

        $this->holdSection($sermon, ServiceSectionType::Song, [
            ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
        ]);

        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->assertSuccessful();

        $sermon->refresh();

        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state);
    }

    /**
     * A micro-section speaks for the sermon only when it could sit inside a
     * published clip. Songs bound every clip — the sermon runs to the next one
     * — so a brief welcome before the first hymn cannot move any talk.
     */
    #[Test]
    public function a_micro_section_a_song_separates_from_every_talk_still_releases_the_sermon(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);

        $this->runSection($sermon, ServiceSectionType::Welcome, 0.0, 20.0, [ServiceStructureValidator::FLAG_MICRO_SECTION]);
        $this->runSection($sermon, ServiceSectionType::Song, 30.0, 300.0);
        $this->runSection($sermon, ServiceSectionType::Sermon, 400.0, 2000.0);
        $this->runSection($sermon, ServiceSectionType::Song, 2010.0, 2200.0);

        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->assertSuccessful();

        $this->assertSame(SermonPublicationState::Published, $sermon->refresh()->publication_state);
    }

    #[Test]
    public function a_micro_section_within_the_sermons_reach_refuses_the_batch(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);

        $this->runSection($sermon, ServiceSectionType::Song, 30.0, 300.0);
        $this->runSection($sermon, ServiceSectionType::Sermon, 400.0, 2000.0);
        $this->runSection($sermon, ServiceSectionType::Prayer, 2000.0, 2015.0, [ServiceStructureValidator::FLAG_MICRO_SECTION]);
        $this->runSection($sermon, ServiceSectionType::Song, 2020.0, 2200.0);

        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('questions the sermon span')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    /**
     * A song video names its own section, so its hold needs no inference — and
     * refusing it must leave the whole batch, sermon included, unreleased.
     */
    #[Test]
    public function a_held_song_section_refuses_its_song_video(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $songVideo = $this->quarantinedSongVideo($operation);

        $section = $this->holdSection($sermon, ServiceSectionType::Song, [
            ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
        ]);
        $songVideo->forceFill(['service_section_id' => $section->id])->save();

        $path = $this->authorisation($operation, [$sermon->id], [$songVideo->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain("Song video {$songVideo->id} is held for review")
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
        $this->assertSame(SermonPublicationState::Quarantined, $songVideo->refresh()->publication_state);
    }

    #[Test]
    public function a_played_recording_refuses_release_of_an_existing_song_video(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $songVideo = $this->quarantinedSongVideo($operation);
        $section = $this->holdSection($sermon, ServiceSectionType::Song, []);
        $section->forceFill(['needs_manual_review' => false, 'metadata' => ['played_recording' => ['partners' => [123]]]])->save();
        $songVideo->update(['service_section_id' => $section->id]);

        $path = $this->authorisation($operation, [$sermon->id], [$songVideo->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('played recording')
            ->assertFailed();

        $this->assertFalse($section->fresh()->needs_manual_review);
        $this->assertSame(SermonPublicationState::Quarantined, $songVideo->fresh()->publication_state);
    }

    /**
     * A review hold is a statement about *new* publication, so it must not turn
     * a completed batch's replay into a failure. HIR7 requires that replay to be
     * an exact no-op, and the gate sits after the completed-attempt return so it
     * stays one even for content held since.
     *
     * This exercises the service's completed-attempt gate directly.
     */
    #[Test]
    public function a_hold_raised_after_release_leaves_a_replay_an_exact_no_op(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $service = app(HistoricSermonPublicationService::class);

        $service->releaseRecords($operation, [$sermon->id], []);

        $this->assertSame(SermonPublicationState::Published, $sermon->refresh()->publication_state);

        $this->holdSection($sermon, ServiceSectionType::Sermon, [
            ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK,
        ]);

        $replayed = $service->releaseRecords($operation, [$sermon->id], []);

        $this->assertSame($sermon->id, $replayed['sermons'][0]->id);
        $this->assertSame(SermonPublicationState::Published, $sermon->refresh()->publication_state);
    }

    /**
     * An exclusion is recorded on the run, but the sermon and song videos that run
     * created were already in quarantine and nothing withdrew them. Release has to
     * refuse them, or a funeral reaches the public archive by being named in a batch.
     * The Sunday sermon a rehearsal duplicates is a different run and still releases.
     */
    #[Test]
    #[DataProvider('operatorExclusionReasons')]
    public function a_batch_naming_an_excluded_runs_records_is_refused(string $reason): void
    {
        $operation = $this->completedOperation();
        $excludedSermon = $this->quarantinedSermon($operation);
        $keptSermon = $this->quarantinedSermon($operation);
        $excludedRun = MediaProcessingLog::query()->where('sermon_id', $excludedSermon->id)->firstOrFail();
        $songVideo = $this->quarantinedSongVideo($operation);
        $songVideo->forceFill([
            'service_section_id' => ServiceSection::factory()->create([
                'media_processing_log_id' => $excludedRun->id,
                'section_type' => ServiceSectionType::Song,
                'needs_manual_review' => false,
            ])->id,
        ])->save();

        $excludedRun->putExclusion($reason, ['recorded_by' => 'operator', 'note' => 'Ruling 2026-09-14.']);

        $path = $this->authorisation($operation, [$excludedSermon->id, $keptSermon->id], [$songVideo->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path, '--dry-run' => true])
            ->expectsOutputToContain("Sermon {$excludedSermon->id} is excluded")
            ->assertFailed();

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain('excluded')
            ->assertFailed();

        $this->assertQuarantineIntact($excludedSermon);
        $this->assertQuarantineIntact($keptSermon);
        $this->assertSame(SermonPublicationState::Quarantined, $songVideo->refresh()->publication_state);

        $withoutExcluded = $this->authorisation($operation, [$keptSermon->id], [], overrides: [
            'batch_key' => 'batch-two',
            'authorisation_id' => 'release-2026-08-11',
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $withoutExcluded])
            ->assertSuccessful();

        $this->assertSame(SermonPublicationState::Published, $keptSermon->refresh()->publication_state);
        $this->assertQuarantineIntact($excludedSermon);
    }

    #[Test]
    public function a_song_video_from_an_excluded_run_is_refused_on_its_own(): void
    {
        $operation = $this->completedOperation();
        $run = MediaProcessingLog::factory()->create(['historic_import_operation_id' => $operation->id]);
        $songVideo = $this->quarantinedSongVideo($operation);
        $songVideo->forceFill([
            'service_section_id' => ServiceSection::factory()->create([
                'media_processing_log_id' => $run->id,
                'section_type' => ServiceSectionType::Song,
                'needs_manual_review' => false,
            ])->id,
        ])->save();

        $run->putExclusion(MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION, ['note' => 'Funeral.']);

        $path = $this->authorisation($operation, [], [$songVideo->id]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->expectsOutputToContain("Song video {$songVideo->id} is excluded")
            ->assertFailed();

        $this->assertSame(SermonPublicationState::Quarantined, $songVideo->refresh()->publication_state);
    }

    /** @return array<string, array{string}> */
    public static function operatorExclusionReasons(): array
    {
        return [
            'rehearsal' => [MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE],
            'rehearsal of an unrecorded service' => [MediaProcessingLog::EXCLUSION_REASON_REHEARSAL],
            'private occasion' => [MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION],
            'no sermon in source' => [MediaProcessingLog::EXCLUSION_REASON_NO_SERMON_IN_SOURCE],
        ];
    }

    /**
     * The dry run exists so an operator learns a batch is unreleasable before
     * signing it, not by watching a live release throw partway through.
     */
    #[Test]
    public function a_dry_run_reports_the_holds_that_would_refuse_the_batch(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);

        $this->holdSection($sermon, ServiceSectionType::Sermon, [
            ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED,
        ]);

        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path, '--dry-run' => true])
            ->expectsOutputToContain('Release would be refused')
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    #[Test]
    public function a_dry_run_verifies_the_authorisation_without_publishing(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], []);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path, '--dry-run' => true])
            ->assertSuccessful();

        $this->assertQuarantineIntact($sermon);
        $this->assertDatabaseMissing('historic_import_journal_entries', [
            'historic_import_operation_id' => $operation->id,
            'event' => 'release_batch_started',
        ]);
    }

    /**
     * D10: one maintainer signs, verifies and owns rollback for a release batch.
     * Reinstating a distinctness check on these three roles would make the only
     * person who can run this command unable to authorise it, so this test is
     * here to fail loudly if that check comes back.
     */
    #[Test]
    public function one_maintainer_may_hold_every_release_role(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], overrides: [
            'roles' => [
                'release_owner' => 'gareth',
                'independent_verifier' => 'gareth',
                'rollback_owner' => 'gareth',
            ],
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->assertSuccessful();

        $sermon->refresh();

        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state);
    }

    /**
     * The roles may name one person but may not be blank: the artifact is still
     * the durable record of who owns rollback during the observation window.
     */
    #[Test]
    public function a_release_role_with_no_named_owner_is_refused(): void
    {
        $operation = $this->completedOperation();
        $sermon = $this->quarantinedSermon($operation);
        $path = $this->authorisation($operation, [$sermon->id], [], overrides: [
            'roles' => [
                'release_owner' => 'gareth',
                'independent_verifier' => 'gareth',
                'rollback_owner' => '',
            ],
        ]);

        $this->artisan('historic-import:release-batch', ['authorisation' => $path])
            ->assertFailed();

        $this->assertQuarantineIntact($sermon);
    }

    private function assertQuarantineIntact(Sermon $sermon): void
    {
        $sermon->refresh();

        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $this->assertSame('historic_quarantine', $sermon->asset_disk);
        $this->assertFalse(
            app(SermonRepository::class)->publicSermonQuery()->whereKey($sermon)->exists(),
        );
    }

    private function completedOperation(
        HistoricImportOperationState $state = HistoricImportOperationState::Complete,
    ): HistoricImportOperation {
        $operation = $this->createHistoricImportOperation(
            app(HistoricImportTargetFingerprint::class)->hash(),
            ['state' => $state],
        );
        $this->artifactRoots[] = storage_path('app/private/historic-import/'.$operation->operation_id);

        return $operation;
    }

    /**
     * Paths are keyed on the record, not just the operation.
     *
     * They used to be operation-scoped only, so two sermons in one batch named
     * the same public destination — and each `put()` overwrote the other's
     * bytes. HIR7's global destination uniqueness refuses that outright, and it
     * should: two records advertising one file means one of them is wrong.
     */
    private function quarantinedSermon(HistoricImportOperation $operation): Sermon
    {
        $sermon = Sermon::factory()->create([
            'date' => '2026-01-04',
            'service' => SermonService::Morning,
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => 'historic_quarantine',
            'historic_import_operation_id' => $operation->id,
            'livestream_processing_id' => null,
        ]);
        $sermon->forceFill([
            'audio_file_path' => "sermons/{$operation->id}/{$sermon->id}/audio.mp3",
            'transcript_file_path' => "sermons/{$operation->id}/{$sermon->id}/transcript.md",
            'video_file_path' => null,
            'thumbnail_file_path' => null,
        ])->save();

        foreach (['audio_file_path', 'transcript_file_path'] as $field) {
            Storage::disk('historic_quarantine')->put(
                (string) $sermon->getAttribute($field),
                "{$field}-bytes-{$sermon->id}",
            );
        }

        /**
         * The run is not decoration. Every one of the 442 quarantined sermons in
         * the corpus has one, and it is the only join that reaches their service
         * sections before release writes `published_sermon_id`. A fixture without
         * it cannot express a held sermon at all.
         */
        MediaProcessingLog::factory()->withSermon($sermon)->create();

        return $sermon->refresh();
    }

    /**
     * Hold one section of the run that produced this sermon.
     *
     * @param  list<string>  $reviewFlags
     */
    private function holdSection(
        Sermon $sermon,
        ServiceSectionType $type,
        array $reviewFlags,
    ): ServiceSection {
        $log = MediaProcessingLog::query()->where('sermon_id', $sermon->id)->firstOrFail();

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => $type,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
                'review_flags' => $reviewFlags,
            ],
        ]);
    }

    /**
     * A timed section of the run that produced this sermon, held when flagged.
     *
     * @param  list<string>  $reviewFlags
     */
    private function runSection(
        Sermon $sermon,
        ServiceSectionType $type,
        float $start,
        float $end,
        array $reviewFlags = [],
    ): ServiceSection {
        $log = MediaProcessingLog::query()->where('sermon_id', $sermon->id)->firstOrFail();

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => $type,
            'section_order' => ServiceSection::query()->where('media_processing_log_id', $log->id)->count(),
            'start_time' => $start,
            'end_time' => $end,
            'needs_manual_review' => $reviewFlags !== [],
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
                'review_flags' => $reviewFlags,
            ],
        ]);
    }

    private function quarantinedSongVideo(HistoricImportOperation $operation, MediaOutputKind $kind = MediaOutputKind::Video): SongVideo
    {
        $songVideo = SongVideo::factory()->quarantined()->create([
            'historic_import_operation_id' => $operation->id,
            'media_kind' => $kind,
            'mime_type' => $kind === MediaOutputKind::Audio ? 'audio/mpeg' : 'video/mp4',
        ]);
        $songVideo->forceFill([
            'video_file_path' => "song-videos/{$operation->id}/{$songVideo->id}/song.".($kind === MediaOutputKind::Audio ? 'mp3' : 'mp4'),
        ])->save();
        Storage::disk('historic_quarantine')->put($songVideo->video_file_path, 'song-video-bytes');

        return $songVideo;
    }

    /**
     * The second authorisation version: each clip's kind and MIME, and the sermons the batch
     * absorbs, are signed with the membership.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function secondVersion(array $overrides): array
    {
        return ['version' => 2, 'song_video_media' => [], 'sermon_redirects' => [], ...$overrides];
    }

    /**
     * @param  list<int>  $sermonIds
     * @param  list<int>  $songVideoIds
     * @param  array<string, mixed>  $overrides
     * @param  list<int>  $songUsageReportIds
     */
    private function authorisation(
        HistoricImportOperation $operation,
        array $sermonIds,
        array $songVideoIds,
        bool $sign = true,
        array $overrides = [],
        array $songUsageReportIds = [],
    ): string {
        $authorisation = [
            'format' => 'crockenhill-historic-release-authorisation',
            'version' => 1,
            'authorisation_id' => 'release-2026-08-10',
            'operation_id' => $operation->operation_id,
            'target_fingerprint' => $operation->target_fingerprint,
            'release_identifier' => config('app.release_identifier'),
            'expires_at' => now()->addHour()->toIso8601String(),
            'batch_key' => 'batch-one',
            'sermon_ids' => $sermonIds,
            'song_video_ids' => $songVideoIds,
            'song_usage_report_ids' => $songUsageReportIds,
            'declared_counts' => [
                'sermons' => count($sermonIds),
                'song_videos' => count($songVideoIds),
                'song_usage_reports' => count($songUsageReportIds),
            ],
            'roles' => [
                'release_owner' => 'person-one',
                'independent_verifier' => 'person-two',
                'rollback_owner' => 'person-three',
            ],
            'observation_ends_at' => now()->addWeek()->toIso8601String(),
            'signature' => ['algorithm' => 'hmac-sha256', 'key_id' => 'test-key', 'digest' => ''],
            ...$overrides,
        ];
        $authorisation['signature']['digest'] = $sign
            ? hash_hmac(
                'sha256',
                CanonicalJson::encode(array_diff_key($authorisation, ['signature' => true])),
                self::SigningKey,
            )
            : str_repeat('0', 64);

        $path = sys_get_temp_dir().'/historic-release-'.uniqid().'.json';
        file_put_contents($path, json_encode($authorisation, JSON_THROW_ON_ERROR));
        $this->authorisationPaths[] = $path;

        return $path;
    }
}
