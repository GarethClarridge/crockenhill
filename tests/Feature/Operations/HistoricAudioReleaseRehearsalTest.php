<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Enums\HistoricImportOperationState;
use App\Enums\SermonPublicationState;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceConvergenceBundle;
use App\Services\ChurchService\HistoricConvergenceLedger;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\HistoricMedia\HistoricProcessingResultBundleImporter;
use App\Services\HistoricMedia\HistoricProcessingResultInventory;
use App\Services\HistoricMedia\ProductionSermonBinding;
use App\Services\Import\HistoricImportApprovalManifest;
use App\Services\Import\HistoricImportMutationFreeze;
use App\Services\Import\HistoricImportProductionGuard;
use App\Services\Import\HistoricImportResourceIdentity;
use App\Services\Import\HistoricImportRuntimePreflight;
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
use Tests\Concerns\BuildsHistoricConvergenceCorpus;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Concerns\NumbersSermonsPastHeldOnes;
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
 * Those cases leave out the church-service half of convergence (Bundle B: items and order of service), which
 * has its own tests. {@see self::a_signed_round_leaves_every_pipeline_made_row_with_the_agreed_text()} runs a
 * whole round through the operator's commands instead, Bundle B and signed approvals included.
 */
class HistoricAudioReleaseRehearsalTest extends TestCase
{
    use BuildsHistoricConvergenceCorpus;
    use CreatesHistoricImportOperations;
    use NumbersSermonsPastHeldOnes;
    use RefreshDatabase;

    private const SigningKey = 'rehearsal-key';

    private string $folder;

    /** Where the closeout reports and the ledger go: the audit writes only below storage/app/private. */
    private string $privateFolder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = storage_path('scratch/release-rehearsal-test-'.bin2hex(random_bytes(8)));
        mkdir($this->folder, 0700, true);
        $this->privateFolder = storage_path('app/private/'.basename($this->folder));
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
        File::deleteDirectory($this->privateFolder);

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
     * The rehearsal #1406 owes before any pipeline-made row is replaced (IR2; X16, X18 and X20): one signed
     * round of four such rows through the commands production runs, with the production guard armed:
     *
     *   census → binding with corrections → operation → ingress block → dry run → signed apply → exact audit →
     *   signed unchanged replay → ingress release → signed cover and closeout → signed release
     *
     * Each row's text is read after every stage. The corrected row must hold the agreed text, which is neither
     * production's old text nor the local run's.
     */
    #[Test]
    public function a_signed_round_leaves_every_pipeline_made_row_with_the_agreed_text(): void
    {
        $rows = $this->pipelineMadeRows();
        [$media, $convergence] = $this->roundBundles($rows);
        $sermons = [];
        $mapping = [];
        foreach ($rows as $date => $row) {
            $audio = "old-{$date}.mp3";
            Storage::disk('production')->put($audio, "old audio {$date}");
            $sermons[$date] = Sermon::factory()->create([
                'date' => $date, 'service' => 'morning', 'slug' => "website-address-{$date}", 'asset_disk' => 'production',
                'audio_file_path' => $audio, 'duration' => 1500.0, 'title_provenance' => null, 'points' => null,
                'publication_state' => SermonPublicationState::Published, ...$row['website'],
            ]);
            $mapping[] = [
                'processing_key' => "imported-run-{$date}", 'target_sermon_id' => $sermons[$date]->id,
                ...(isset($row['corrections']) ? ['corrections' => $row['corrections']] : []),
            ];
        }
        $ids = array_column($sermons, 'id');
        $before = array_map(fn (Sermon $sermon): array => $this->surfaces($sermon->fresh()), $sermons);
        foreach ($before as $date => $surfaces) {
            $this->assertSame([200, 200], [$surfaces['page'], $surfaces['api']], $date);
        }

        // Binding, on the operator's computer.
        $this->runCommand('historic-import:production-census', ['--output' => "{$this->folder}/census.jsonl"]);
        $this->runCommand('historic-import:bind-production-sermons', [
            '--bundle' => $this->jsonFile('bundle-a', $media), '--census' => "{$this->folder}/census.jsonl",
            '--mapping' => $this->jsonFile('mapping', $mapping), '--output' => "{$this->folder}/bound-a.json",
        ]);
        $bound = app(HistoricProcessingResultBundle::class)->decode((string) file_get_contents("{$this->folder}/bound-a.json"));
        $convergence = app(ChurchServiceConvergenceBundle::class)->make(
            $convergence['batch_hash'], $bound['bundle_hash'], $convergence['processing_fingerprint'], $convergence['services'],
        );
        $bundles = ['media-bundle' => "{$this->folder}/bound-a.json", 'convergence-bundle' => $this->jsonFile('bundle-b', $convergence)];

        // The operation, on a database the guard takes for production.
        Config::set('church.historic_corpus.production_database_anchor', app(HistoricImportResourceIdentity::class)->databaseAnchor());
        $this->assertTrue(app(HistoricImportProductionGuard::class)->guardsCurrentEnvironment());
        $operation = $this->prepareOperation($bound, $convergence);
        $this->runCommand('import:ingress', ['action' => 'block', '--operation' => $operation->operation_id, '--reason' => 'rehearsal', '--by' => 'operator']);

        // Apply. Without the approval, or with one signed for another plan, nothing is written.
        [$apply, $planHash] = $this->dryRun($bundles, $operation);
        $live = $this->liveState();
        $this->assertStringContainsString('no approved G8 import operation', $this->runCommand('service-tracking:converge-historic-service', $apply, 1));
        $this->assertStringContainsString('does not match this plan', $this->runApproved($apply, $operation, $bound, str_repeat('0', 64), 1));
        $this->assertSame($live, $this->liveState());
        $output = $this->runApproved($apply, $operation, $bound, $planHash);
        $this->assertStringContainsString('Services applied: 4', $output);
        $this->assertStringNotContainsString('held', $output);
        $this->assertAgreedText($rows, $sermons, 'apply');
        foreach ($sermons as $date => $sermon) {
            $this->assertSame(404, $this->surfaces($sermon->fresh())['page'], "{$date} is in quarantine until release");
        }

        // The exact audit.
        $audit = ['bundle' => $bundles['convergence-bundle'], '--media-bundle' => $bundles['media-bundle']];
        $this->assertStringContainsString('audit passed for 4 service(s)', $this->runCommand('service-tracking:audit-convergence', $audit));
        $this->assertAgreedText($rows, $sermons, 'audit');

        // The replay changes nothing.
        $live = $this->liveState();
        [$apply, $planHash] = $this->dryRun($bundles, $operation);
        $output = $this->runApproved($apply, $operation, $bound, $planHash);
        $this->assertSame(4, substr_count($output, 'Created assets: 0'), $output);
        $this->assertSame($live, $this->liveState());
        $this->assertTrue(collect(app(HistoricConvergenceLedger::class)->entries($operation->operation_id))->contains('event', 'exact_noop_rerun'));
        $this->assertAgreedText($rows, $sermons, 'replay');

        // Closeout, then the separately signed release.
        $this->runCommand('import:ingress', ['action' => 'release', '--operation' => $operation->operation_id]);
        $this->closeOutRound($operation, $rows);
        $this->publish($operation, $ids);
        $this->assertAgreedText($rows, $sermons, 'release');
        $this->assertStringContainsString('audit passed for 4 service(s)', $this->runCommand('service-tracking:audit-convergence', $audit));

        foreach ($sermons as $date => $sermon) {
            $sermon->refresh();
            $page = '/christ/talks/'.$sermon->date->format('Y/m')."/website-address-{$date}";
            $this->assertSame([...$before[$date], 'itunes_duration' => '00:29:31', 'in_sitemap' => true], $this->surfaces($sermon), $date);
            $this->get($page)->assertOk()->assertSee($rows[$date]['agreed']['title']);
            $this->get("/christ/sermons/website-address-{$date}")->assertStatus(301)->assertRedirect(url($page));
            $this->assertSame("new audio {$date}", Storage::disk('production')->get((string) $sermon->audio_file_path));
            $this->assertSame("old audio {$date}", Storage::disk('production')->get("old-{$date}.mp3"), 'the replaced bytes are kept');
        }
    }

    /**
     * What the website holds, what the local run says, and what the row must hold afterwards.
     *
     * @return array<string, array{website: array<string, mixed>, local: array<string, mixed>, corrections?: array<string, string>, agreed: array<string, mixed>}>
     */
    private function pipelineMadeRows(): array
    {
        $passage = static fn (string $reference): int => ScripturePassage::factory()->create(['normalized_reference' => $reference])->id;
        $preacher = static fn (string $name): array => ['preacher' => $name, 'preacher_id' => Preacher::factory()->create(['name' => $name])->id];
        $website = [...$preacher('Website Preacher'), 'preacher_source' => 'speaker_model'];
        $local = [...$preacher('Local Preacher'), 'preacher_source' => 'speaker_model'];
        $placeholder = [...$preacher('Visiting Speaker'), 'preacher_source' => 'default'];
        $byHand = [...$preacher('Hand Entered Guest'), 'preacher_source' => 'manual'];
        $text = static fn (string $from, string $reference, ?string $series): array => [
            'title' => "{$from} title", 'reference' => $reference, 'series' => $series, 'summary' => "{$from} summary",
            'meta_description' => "{$from} description", 'points' => ["{$from} point"],
        ];
        $romans = $passage('Romans 5:1-5');
        $john = $passage('John 3:16');
        $agreed = $passage('Romans 5:1-11');

        return [
            // Titles, references and series the operator settled by hand.
            '2025-03-02' => [
                'website' => ['source_type' => 'livestream', ...$text('Website', 'John 3:16', 'Romans'), 'scripture_passage_id' => $john, ...$website],
                'local' => [...$text('Local', 'Romans 5:1-5', 'The Book of Romans, Verse by Verse'), 'scripture_passage_id' => $romans, ...$local],
                'corrections' => ['title' => 'Peace with God', 'reference' => 'Romans 5:1-11', 'series' => 'Letter to the Romans'],
                'agreed' => [
                    ...$text('Local', 'Romans 5:1-11', 'Letter to the Romans'), 'title' => 'Peace with God',
                    'preacher' => 'Local Preacher', 'scripture_passage_id' => $agreed, 'chapters' => ['Romans 5'],
                ],
            ],
            // The local run left most of it blank.
            '2025-03-09' => [
                'website' => ['source_type' => 'video_upload', ...$text('Website', 'John 3:16', 'Gospel of John'), 'scripture_passage_id' => $john, ...$website],
                'local' => ['title' => 'Local title', 'reference' => null, 'series' => null, 'summary' => null, 'meta_description' => ' ', 'points' => [], ...$placeholder],
                'agreed' => [
                    ...$text('Website', 'John 3:16', 'Gospel of John'), 'title' => 'Local title',
                    'preacher' => 'Website Preacher', 'scripture_passage_id' => $john, 'chapters' => ['John 3'],
                ],
            ],
            // Someone chose the preacher in the admin form.
            '2025-03-16' => [
                'website' => ['source_type' => 'audio_upload', ...$text('Website', 'John 3:16', null), 'scripture_passage_id' => $john, ...$byHand],
                'local' => [...$text('Local', 'Romans 5:1-5', 'Romans'), 'scripture_passage_id' => $romans, ...$local],
                'agreed' => [
                    ...$text('Local', 'Romans 5:1-5', 'Romans'),
                    'preacher' => 'Hand Entered Guest', 'scripture_passage_id' => $romans, 'chapters' => ['Romans 5'],
                ],
            ],
            // The website already names the series.
            '2025-03-23' => [
                'website' => ['source_type' => 'livestream', ...$text('Website', 'John 3:16', 'Life of David'), 'scripture_passage_id' => $john, ...$website],
                'local' => [...$text('Local', 'Romans 5:1-5', 'The Life and Times of King David'), 'scripture_passage_id' => $romans, ...$local],
                'agreed' => [
                    ...$text('Local', 'Romans 5:1-5', 'Life of David'),
                    'preacher' => 'Local Preacher', 'scripture_passage_id' => $romans, 'chapters' => ['Romans 5'],
                ],
            ],
        ];
    }

    /**
     * Bundle A with one local sermon per date, as the inventory exports it, and its reviewed Bundle B.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function roundBundles(array $rows): array
    {
        // The corpus imports each graph once to read it back, so that goes to a disk of its own.
        Storage::fake('local');
        Config::set('media-processing.storage.historic_quarantine_disk', 'local');
        [$media, $convergence] = $this->corpus(array_keys($rows));
        Config::set('media-processing.storage.historic_quarantine_disk', 'historic_quarantine');
        $inventory = app(HistoricProcessingResultInventory::class);

        foreach ($media['services'] as &$service) {
            $date = $service['date'];
            $path = "local-{$date}.mp3";
            $sermon = Sermon::factory()->create([
                'date' => $date, 'service' => 'morning', 'slug' => "local-address-{$date}", 'audio_file_path' => $path,
                'duration' => 1800.0, 'audio_duration' => 1771.5, 'source_type' => 'livestream', ...$rows[$date]['local'],
            ]);
            $run = MediaProcessingLog::factory()->livestream()->completed()->create([
                'processing_id' => $service['media_graph']['processing_key'], 'sermon_id' => $sermon->id, 'church_service_id' => null,
                'processing_metadata' => ['service_artifacts' => []],
            ]);
            $publication = $inventory->build($run)['publications'][0];
            $run->deleteQuietly();
            $sermon->deleteQuietly();

            $service['media_graph']['publications'] = [$publication];
            $service['media_graph']['logical_hash'] = $inventory->logicalHash($service['media_graph']);
            Storage::disk('historic_staging')->put($path, "new audio {$date}");
            $service['assets'][] = [
                'path' => $path, 'size' => strlen("new audio {$date}"), 'sha256' => hash('sha256', "new audio {$date}"),
                'kind' => 'audio', 'roles' => ["publication:{$publication['publication_key']}:audio_file_path"],
            ];
        }
        unset($service);

        return [
            app(HistoricProcessingResultBundle::class)->make($media['batch_hash'], $media['processing_fingerprint'], $media['services']),
            $convergence,
        ];
    }

    /**
     * @param  array<string, mixed>  $bound
     * @param  array<string, mixed>  $convergence
     */
    private function prepareOperation(array $bound, array $convergence): HistoricImportOperation
    {
        Config::set([
            'filesystems.disks.historic_quarantine.visibility' => 'private',
            'media-processing.storage.temp_disk_min_free_gb' => 0,
        ]);
        mkdir($this->privateFolder, 0700, true);
        $this->app->instance(HistoricConvergenceLedger::class, new HistoricConvergenceLedger("{$this->privateFolder}/ledger.jsonl"));
        // Runtime evidence describes the host, so it is not this test's to prove; the command still demands it.
        $runtime = $this->createStub(HistoricImportRuntimePreflight::class);
        $runtime->method('fingerprint')->willReturn(str_repeat('d', 64));
        $this->app->instance(HistoricImportRuntimePreflight::class, $runtime);

        $this->runCommand('historic-import:prepare-operation', [
            'batch' => 'rehearsal', 'plan-hash' => str_repeat('a', 64),
            '--manifest' => ['historic_video='.str_repeat('b', 64), "video_services={$bound['bundle_hash']}", "convergence={$convergence['bundle_hash']}"],
            '--runtime-evidence' => $this->jsonFile('runtime', ['storage' => ['quarantine_verified_as' => 'www']]),
            '--deadline' => now()->addDay()->startOfSecond()->toIso8601String(),
        ]);

        return HistoricImportOperation::query()->sole();
    }

    /**
     * The dry run, and the arguments of the apply it approves.
     *
     * @param  array<string, string>  $bundles
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function dryRun(array $bundles, HistoricImportOperation $operation): array
    {
        $arguments = [...$bundles, '--all' => true, '--operation-id' => $operation->operation_id];
        $output = $this->runCommand('service-tracking:converge-historic-service', $arguments);
        $this->assertSame(1, preg_match('/^Plan hash: ([a-f0-9]{64})$/m', $output, $hash), $output);
        $this->assertSame(1, preg_match('/^Expires at: (\S+)$/m', $output, $expiry), $output);

        return [[...$arguments, '--expires-at' => $expiry[1], '--plan-hash' => $hash[1], '--apply' => true], $hash[1]];
    }

    /**
     * An apply with its signed approval set for this one command, as `docker compose exec -e` does.
     *
     * @param  array<string, mixed>  $apply
     * @param  array<string, mixed>  $bound
     */
    private function runApproved(array $apply, HistoricImportOperation $operation, array $bound, string $planHash, int $exitCode = 0): string
    {
        $path = $this->signedFile('approval', [
            'format' => HistoricImportApprovalManifest::Format,
            'version' => HistoricImportApprovalManifest::Version,
            'approval_id' => 'rehearsal-approval',
            'operation_id' => $operation->operation_id,
            'binding_hash' => $operation->binding_hash,
            'target_fingerprint' => $operation->target_fingerprint,
            'release_identifier' => config('app.release_identifier'),
            'expires_at' => now()->addHour()->toIso8601String(),
            'permitted_commands' => ['service-tracking:converge-historic-service --apply'],
            'round' => [
                'label' => 'rehearsal', 'manifest_hash' => $bound['batch_hash'], 'plan_hash' => $planHash,
                'backup_receipt' => ['dump' => 'round.sql.gz', 'sha256' => str_repeat('d', 64), 'test_restored_on' => now()->toDateString()],
            ],
            'roles' => array_fill_keys(['incident_commander', 'operator', 'independent_verifier', 'monitoring_owner'], 'operator'),
        ]);
        Config::set('church.historic_corpus.production_import_approval', $path);

        try {
            return $this->runCommand('service-tracking:converge-historic-service', $apply, $exitCode);
        } finally {
            Config::set('church.historic_corpus.production_import_approval');
            $this->app->forgetInstance(HistoricImportMutationFreeze::class);
        }
    }

    /**
     * The round's reviewed reports, their signed cover and the closeout it completes.
     *
     * @param  array<string, mixed>  $rows
     */
    private function closeOutRound(HistoricImportOperation $operation, array $rows): void
    {
        $binding = ['operation_id' => $operation->operation_id, 'manifest_hash' => $operation->manifest_hashes['historic_video'], 'plan_hash' => $operation->plan_hash];
        $items = array_map(static fn (string $date): array => ['item_key' => "{$date}-morning"], array_keys($rows));
        $reports = [
            'video-status' => [...$binding, 'open_runs' => 0, 'historic_queue_depth' => 0],
            'expectation' => [...$binding, 'items' => $items, 'exclusions' => []],
            'membership-census' => [
                ...$binding, 'counts' => ['complete' => count($items), 'excluded' => 0, 'unresolved' => 0],
                'items' => array_map(static fn (array $item): array => [...$item, 'disposition' => 'complete', 'reason' => 'applied and audited'], $items),
            ],
            'asset-audit' => ['missing_asset_references' => 0],
            'scripture-settlement' => ['public_exposure' => 0],
            'operation-ledger' => [
                'live_jobs' => 0, 'external_notifications_sent' => 0,
                'nested_jobs' => ['unsettled' => 0, 'failed_settled' => 0], 'failed_nested_jobs' => [],
            ],
            'cost-duration' => ['all_runs' => ['runs_missing_timing_count' => 0, 'retried_run_count' => 0]],
        ];
        foreach ($reports as $name => $report) {
            file_put_contents("{$this->privateFolder}/{$name}.json", json_encode($report, JSON_THROW_ON_ERROR));
        }
        $this->runCommand('historic-import:build-video-round-cover', [
            'operation' => $operation->operation_id, 'directory' => $this->privateFolder,
            'expectation' => "{$this->privateFolder}/expectation.json", 'output' => "{$this->privateFolder}/cover.json",
            '--backup-dump' => 'round.sql.gz', '--backup-sha256' => str_repeat('d', 64), '--backup-restored-on' => now()->toDateString(),
        ]);
        $this->runCommand('historic-import:complete-video-round-closeout', [
            'operation' => $operation->operation_id, 'cover' => "{$this->privateFolder}/cover.json",
        ]);
        $this->assertSame(HistoricImportOperationState::Complete, $operation->fresh()?->state);
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, Sermon>  $sermons
     */
    private function assertAgreedText(array $rows, array $sermons, string $stage): void
    {
        foreach ($sermons as $date => $sermon) {
            $sermon = $sermon->fresh();
            $chapters = $sermon->scriptureFilters()->get()->map(static fn ($filter): string => "{$filter->bible_book} {$filter->bible_chapter}")->all();
            $agreed = $rows[$date]['agreed'];
            $this->assertEquals($agreed, [...$sermon->only(array_diff(array_keys($agreed), ['chapters'])), 'chapters' => $chapters], "{$date} after {$stage}");
            $this->assertSame("website-address-{$date}", $sermon->slug);
        }
    }

    /**
     * Every row a round writes and every quarantined file, so an unchanged replay can be proved.
     *
     * @return array<string, string>
     */
    private function liveState(): array
    {
        $state = [];
        foreach (['sermons', 'sermon_scripture_filters', 'media_processing_logs', 'livestream_segments', 'service_sections', 'church_services', 'church_service_items', 'church_service_source_records', 'church_service_review_sessions', 'preachers', 'preacher_aliases'] as $table) {
            $state[$table] = hash('sha256', DB::table($table)->orderBy('id')->get()->toJson());
        }
        foreach (Storage::disk('historic_quarantine')->allFiles() as $file) {
            $state[$file] = hash('sha256', (string) Storage::disk('historic_quarantine')->get($file));
        }

        return $state;
    }

    /** @param array<string, mixed> $arguments */
    private function runCommand(string $command, array $arguments, int $exitCode = 0): string
    {
        $actual = Artisan::call($command, $arguments);
        $output = Artisan::output();
        $this->assertSame($exitCode, $actual, "{$command}: {$output}");

        return $output;
    }

    /** @param array<array-key, mixed> $contents */
    private function jsonFile(string $name, array $contents): string
    {
        file_put_contents("{$this->folder}/{$name}.json", json_encode($contents, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

        return "{$this->folder}/{$name}.json";
    }

    /** @param array<string, mixed> $contents */
    private function signedFile(string $name, array $contents): string
    {
        return $this->jsonFile($name, [...$contents, 'signature' => [
            'algorithm' => 'hmac-sha256', 'key_id' => 'rehearsal',
            'digest' => hash_hmac('sha256', CanonicalJson::encode($contents), self::SigningKey),
        ]]);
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

        return $this->publish($operation, $sermonIds, $redirects);
    }

    /**
     * The signed release of a closed operation, returning the authorisation's path.
     *
     * @param  list<int>  $sermonIds
     * @param  list<array{from_sermon_id: int, to_sermon_id: int}>  $redirects
     */
    private function publish(HistoricImportOperation $operation, array $sermonIds, array $redirects = []): string
    {
        $path = $this->signedFile('authorisation', [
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
        ]);
        $this->runCommand('historic-import:release-batch', ['authorisation' => $path, '--dry-run' => true]);
        $this->runCommand('historic-import:release-batch', ['authorisation' => $path]);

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
