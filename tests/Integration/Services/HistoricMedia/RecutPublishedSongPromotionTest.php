<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Enums\AudioProfile;
use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\HistoricMedia\HistoricAssetPromotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

/**
 * A song re-cut after its clip was promoted must reach quarantine (run 1306, 2026-11-14).
 *
 * `sections:recut` re-cut two published songs whose planned ends had moved, and the handler
 * republished them to their song paths on staging. Promotion then refused both, because the
 * quarantine copy from the earlier promotion differed and nothing told promotion the
 * replacement was intended: the only replacement authority was the run-wide one a sermon
 * re-extraction issues, and a clips-only recut stores no sermon.
 */
class RecutPublishedSongPromotionTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('historic_staging');
        Storage::fake('historic_quarantine');

        config()->set('media-processing.storage.historic_staging_disk', 'historic_staging');
        config()->set('media-processing.storage.historic_quarantine_disk', 'historic_quarantine');
        config()->set('media-processing.storage.temp_disk', 'local');
        config()->set('media-processing.storage.sermon_disk', 'historic_staging');
        config()->set('media-processing.storage.transcript_disk', 'historic_staging');
        config()->set('thumbnail-generation.storage.disk', 'historic_staging');
    }

    #[Test]
    public function a_recut_of_an_already_promoted_song_replaces_its_quarantine_copy(): void
    {
        [$log, $section, $songPath] = $this->promotedSong('the first cut');

        $this->recutAndRepublish($section, 'the re-cut with its end moved');

        $authority = $section->fresh()->metadata->raw['song_video_extraction']['promotion_replacement'];
        $this->assertSame($songPath, $authority['path']);
        $this->assertSame(strlen('the re-cut with its end moved'), $authority['size']);
        $this->assertSame(hash('sha256', 'the re-cut with its end moved'), $authority['sha256']);

        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $this->assertSame('the re-cut with its end moved', Storage::disk('historic_quarantine')->get($songPath));
        Storage::disk('historic_quarantine')->assertMissing($songPath.'.replacing');
        Storage::disk('historic_staging')->assertMissing($songPath);
        $songVideo = SongVideo::query()->where('service_section_id', $section->id)->sole();
        $this->assertSame('historic_quarantine', $songVideo->asset_disk);
        $this->assertSame('historic_quarantine', $section->fresh()->asset_disk);
    }

    #[Test]
    public function the_replacement_authority_is_spent_once_the_replacement_is_verified(): void
    {
        [$log, $section, $songPath] = $this->promotedSong('the first cut');
        $this->recutAndRepublish($section, 'the re-cut with its end moved');

        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $this->assertArrayNotHasKey(
            'promotion_replacement',
            $section->fresh()->metadata->raw['song_video_extraction'],
        );

        Storage::disk('historic_staging')->put($songPath, 'bytes nothing published');

        try {
            app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
            $this->fail('A spent authority replaced a quarantine copy a second time.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('differs', $exception->getMessage());
        }

        $this->assertSame('the re-cut with its end moved', Storage::disk('historic_quarantine')->get($songPath));
    }

    /**
     * The authority names the bytes the handler published. Anything else at the song path is
     * the same-path conflict promotion exists to refuse, even on a section that was re-published.
     */
    #[Test]
    public function staging_bytes_other_than_the_republished_cut_are_still_refused(): void
    {
        [$log, $section, $songPath] = $this->promotedSong('the first cut');
        $this->recutAndRepublish($section, 'the re-cut with its end moved');
        Storage::disk('historic_staging')->put($songPath, 'the re-cut, rewritten after');

        try {
            app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
            $this->fail('Promotion replaced quarantine with bytes the authority does not name.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('differs', $exception->getMessage());
        }

        $this->assertSame('the first cut', Storage::disk('historic_quarantine')->get($songPath));
        Storage::disk('historic_staging')->assertExists($songPath);
    }

    /** A first publication replaces nothing, so it records no authority to replace anything. */
    #[Test]
    public function a_first_publication_records_no_replacement_authority(): void
    {
        [, $section] = $this->promotedSong('the first cut');

        $this->assertArrayNotHasKey(
            'promotion_replacement',
            $section->fresh()->metadata->raw['song_video_extraction'],
        );
    }

    /**
     * A review after a corpus round re-cuts clips without starting a new generation, so the
     * second cut must not collide with the promoted first one, which is kept.
     */
    #[Test]
    public function a_second_cut_in_one_corpus_generation_promotes_beside_the_first(): void
    {
        $generation = (string) Str::uuid();
        [$log, $section] = $this->promotedSong('the first cut', $generation);
        $firstPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;

        $this->recutAndRepublish($section, 'the cut after review', $generation);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $secondPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        $this->assertNotSame($firstPath, $secondPath);
        $this->assertSame('the first cut', Storage::disk('historic_quarantine')->get($firstPath));
        $this->assertSame('the cut after review', Storage::disk('historic_quarantine')->get($secondPath));
    }

    /**
     * Journey 4 re-cut (2026-12-14): eight songs last published by the final round, at paths of their
     * corpus generation, were re-cut by `sections:recut` outside any generation. The handler published
     * them to their bare song paths, where the copies from before the round are kept in quarantine, and
     * promotion refused the differing bytes. A song that has left its bare path never returns to it: the
     * re-cut publishes beside every earlier cut, all of which are kept.
     */
    #[Test]
    public function an_ordinary_recut_after_a_corpus_generation_promotes_beside_every_earlier_cut(): void
    {
        [$log, $section, $barePath] = $this->promotedSong('the cut before the round');
        $log->markAsReExtraction(corpusRerun: true);
        $this->recutAndRepublish($section, 'the round\'s cut', 'generation');
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        $roundPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;

        $log->fresh()->markAsReExtraction();
        $this->recutAndRepublish($section, 'the re-cut after the round');
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $recutPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        $this->assertNotContains($recutPath, [$barePath, $roundPath]);
        $this->assertSame('the cut before the round', Storage::disk('historic_quarantine')->get($barePath));
        $this->assertSame('the round\'s cut', Storage::disk('historic_quarantine')->get($roundPath));
        $this->assertSame('the re-cut after the round', Storage::disk('historic_quarantine')->get($recutPath));
    }

    /**
     * The eight songs refused on 2026-12-14 were left with their song video rewritten to the bare path before
     * promotion refused it, so the row no longer says the song had left it. The kept copy of the round's cut in
     * quarantine still does, and a re-cut must not replace the copy from before the round.
     */
    #[Test]
    public function a_recut_after_a_refused_promotion_still_keeps_the_copy_at_the_bare_path(): void
    {
        [$log, $section, $barePath] = $this->promotedSong('the cut before the round');
        $log->markAsReExtraction(corpusRerun: true);
        $this->recutAndRepublish($section, 'the round\'s cut', 'generation');
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        $roundPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        SongVideo::query()->where('service_section_id', $section->id)
            ->update(['video_file_path' => $barePath, 'asset_disk' => 'historic_staging']);

        $log->fresh()->markAsReExtraction();
        $this->recutAndRepublish($section, 'the re-cut after the round');
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $recutPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        $this->assertNotContains($recutPath, [$barePath, $roundPath]);
        $this->assertSame('the cut before the round', Storage::disk('historic_quarantine')->get($barePath));
        $this->assertSame('the round\'s cut', Storage::disk('historic_quarantine')->get($roundPath));
        $this->assertSame('the re-cut after the round', Storage::disk('historic_quarantine')->get($recutPath));
    }

    /**
     * A re-cut whose plan is unchanged reuses the extracted file, so the eight refused songs could not be repaired
     * by re-cutting them: each reused the refused file at its bare path and promotion refused it again (2026-12-14,
     * 21:30). A cut stuck on staging at a bare path that quarantine already keeps, beside the song's own-path cuts,
     * is not reused, so the re-cut publishes it afresh.
     */
    #[Test]
    public function a_cut_refused_at_the_bare_path_is_not_reused(): void
    {
        [$log, $section, $barePath] = $this->promotedSong('the cut before the round');
        $log->markAsReExtraction(corpusRerun: true);
        $this->recutAndRepublish($section, 'the round\'s cut', 'generation');
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        $handler = app(SongPublicationHandler::class);
        $this->assertTrue($handler->hasReusableExtractedMedia($section->fresh()));

        Storage::disk('historic_staging')->put($barePath, 'the refused re-cut');
        SongVideo::query()->where('service_section_id', $section->id)
            ->update(['video_file_path' => $barePath, 'asset_disk' => 'historic_staging']);
        $section->fresh()->update(['extracted_video_path' => $barePath, 'asset_disk' => 'historic_staging']);

        $this->assertFalse($handler->hasReusableExtractedMedia($section->fresh()));
    }

    /**
     * 731 and 3447 (2026-12-15): published and promoted in September, then withdrawn, so no song video names the
     * cut quarantine keeps at the bare path. Released by the stem-based end hold, their re-cuts published to the bare
     * path and promotion refused them. A song whose bare path quarantine already keeps, under no live publication
     * of it, publishes beside it.
     */
    #[Test]
    public function a_withdrawn_songs_recut_promotes_beside_the_cut_kept_at_its_bare_path(): void
    {
        [$log, $section, $barePath] = $this->promotedSong('the September cut');
        $this->withdraw($section);

        $log->fresh()->markAsReExtraction();
        $this->recutAndRepublish($section, 'the re-cut after the hold was released');
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $recutPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        $this->assertNotSame($barePath, $recutPath);
        $this->assertSame('the September cut', Storage::disk('historic_quarantine')->get($barePath));
        $this->assertSame('the re-cut after the hold was released', Storage::disk('historic_quarantine')->get($recutPath));
    }

    /** The same withdrawn song's cut, already refused at the bare path, is cut again rather than reused. */
    #[Test]
    public function a_withdrawn_songs_cut_refused_at_the_bare_path_is_not_reused(): void
    {
        [, $section, $barePath] = $this->promotedSong('the September cut');
        $this->withdraw($section);
        Storage::disk('historic_staging')->put($barePath, 'the refused re-cut');
        $section->fresh()->update(['extracted_video_path' => $barePath, 'asset_disk' => 'historic_staging']);

        $this->assertFalse(app(SongPublicationHandler::class)->hasReusableExtractedMedia($section->fresh()));
    }

    /** A first cut waiting on staging for its first promotion collides with nothing, so it is reused. */
    #[Test]
    public function a_first_cut_waiting_for_promotion_is_reused(): void
    {
        [, $section, $barePath] = $this->promotedSong('the first cut');
        Storage::disk('historic_quarantine')->delete($barePath);
        Storage::disk('historic_staging')->put($barePath, 'the first cut');
        $section->update(['extracted_video_path' => $barePath, 'asset_disk' => 'historic_staging']);

        $this->assertTrue(app(SongPublicationHandler::class)->hasReusableExtractedMedia($section->fresh()));
    }

    /**
     * A historic run whose song was published and promoted once.
     *
     * @return array{0: MediaProcessingLog, 1: ServiceSection, 2: string}
     */
    private function promotedSong(string $firstCut, ?string $generation = null): array
    {
        $operation = $this->createHistoricImportOperation();
        $churchService = ChurchService::factory()->create(['date' => '2021-09-26']);
        $song = Song::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => $song->id,
        ]);
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => MediaType::Livestream,
            'status' => ProcessingStatus::Processing,
            'historic_import_operation_id' => $operation->id,
            'church_service_id' => $churchService->id,
        ]);
        $candidatePath = 'section-publications/candidate/video.mp4';
        Storage::disk('historic_staging')->put($candidatePath, $firstCut);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'asset_disk' => 'historic_staging',
            'extracted_video_path' => $candidatePath,
            'extracted_at' => now(),
            'start_time' => 60.0,
            'end_time' => 240.0,
            'metadata' => ['publication_candidate_extraction' => $this->candidate($generation)],
        ]);

        if ($generation !== null) {
            $log->markAsReExtraction(corpusRerun: true);
        }

        app(SongPublicationHandler::class)->publish(PublicationCandidateFixture::recordDigests($section));
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $songPath = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        if ($generation === null) {
            $this->assertSame('sermons/songs/'.$song->id.'/'.$section->id.'.mp4', $songPath);
        }
        $this->assertSame($firstCut, Storage::disk('historic_quarantine')->get($songPath));
        Storage::disk('historic_staging')->assertMissing($songPath);

        return [$log, $section->fresh(), $songPath];
    }

    /** A published song taken down for review: its song video goes, the cut it published stays in quarantine. */
    private function withdraw(ServiceSection $section): void
    {
        SongVideo::query()->where('service_section_id', $section->id)->delete();
        $section->fresh()->update(['publication_status' => ServiceSectionPublicationStatus::NotApplicable->value, 'published_at' => null, 'published_sermon_id' => null]);
    }

    /** What `sections:recut` does to a published song whose cut changed: a new candidate, published in place. */
    private function recutAndRepublish(ServiceSection $section, string $recut, ?string $generation = null): void
    {
        $candidatePath = 'section-publications/candidate/video.mp4';
        Storage::disk('historic_staging')->put($candidatePath, $recut);
        $section->refresh();
        $section->update([
            'asset_disk' => 'historic_staging',
            'extracted_video_path' => $candidatePath,
            'metadata' => [
                ...($section->metadata?->toArray() ?? []),
                'publication_candidate_extraction' => $this->candidate($generation),
            ],
        ]);

        app(SongPublicationHandler::class)->publish(PublicationCandidateFixture::recordDigests($section));
    }

    /** @return array<string, mixed> */
    private function candidate(?string $generation): array
    {
        return [
            ...PublicationCandidateFixture::current(AudioProfile::Music),
            ...($generation === null ? [] : ['candidate_id' => (string) Str::uuid(), 'corpus_generation' => $generation]),
        ];
    }
}
