<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\SermonCreationOptions;
use App\Enums\PreacherSource;
use App\Enums\SermonSourceType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Sermon\SermonCreationService;
use App\Support\NonPersonPreacherName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An ID3 artist tag that names no person must not become a confirmed preacher.
 *
 * Eighteen archive recordings carry a track code ("081A") and several more a title ("The
 * Gospel Of John"), and each became a confirmed `id3` speaker. The voice library, the naming
 * rule and any speaker page trust a confirmed name, so the fix sits where confirmation is
 * granted (video plan §4.1f W12 step 5).
 */
class NonPersonPreacherNameTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function nonPersonTags(): array
    {
        return [
            'track code A side' => ['081A'],
            'track code B side' => ['090B'],
            'lower case track code' => ['087b'],
            'padded track code' => ['  083A '],
            'a title' => ['The Gospel Of John'],
            'a title, shouted' => ['PALM SUNDAY'],
            'a title, spaced' => ['God  Is With   Us'],
            'the placeholder name itself' => ['Visiting Speaker'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function personTags(): array
    {
        return [
            'a full name' => ['Bryan Martin'],
            'a name with a doctor title' => ['Dr. Gwyn Jordan'],
            'a name with a number-like surname part' => ['Peter Clarridge'],
            'a speaker with others' => ['Steve Marchant And Others'],
            'an organisation naming where the speaker came from' => ['Elam Ministries'],
            'a single word' => ['Dave'],
            'a three-digit name that is not a track code' => ['Smith 081'],
        ];
    }

    #[Test]
    #[DataProvider('nonPersonTags')]
    public function it_recognises_a_tag_that_names_no_person(string $tag): void
    {
        $this->assertTrue(NonPersonPreacherName::matches($tag));
    }

    #[Test]
    #[DataProvider('personTags')]
    public function it_leaves_a_real_name_alone(string $tag): void
    {
        $this->assertFalse(NonPersonPreacherName::matches($tag));
    }

    #[Test]
    #[DataProvider('nonPersonTags')]
    public function a_non_person_id3_tag_is_not_a_confirmed_preacher(string $tag): void
    {
        $sermon = $this->createWithId3Preacher($tag);

        $this->assertSame('Visiting Speaker', $sermon->preacher);
        $this->assertSame(PreacherSource::Default, $sermon->preacher_source);
        $this->assertTrue($sermon->needs_preacher_review);

        // The placeholder preacher exists by design; every other junk tag must not gain a record.
        if (mb_strtolower(trim($tag)) !== 'visiting speaker') {
            $this->assertDatabaseMissing('preachers', ['name' => Str::title(trim(preg_replace('/\s+/', ' ', $tag) ?? $tag))]);
        }
    }

    #[Test]
    public function a_real_id3_name_is_still_confirmed(): void
    {
        $sermon = $this->createWithId3Preacher('Bryan Martin');

        $this->assertSame('Bryan Martin', $sermon->preacher);
        $this->assertSame(PreacherSource::Id3, $sermon->preacher_source);
        $this->assertFalse($sermon->needs_preacher_review);
    }

    /**
     * The list lives in config so a new junk tag is a one-line change, not a code change.
     */
    #[Test]
    public function the_named_list_comes_from_configuration(): void
    {
        $this->assertFalse(NonPersonPreacherName::matches('Easter Morning'));

        config(['media-processing.preacher.non_person_names' => ['easter morning']]);

        $this->assertTrue(NonPersonPreacherName::matches('Easter Morning'));
    }

    private function createWithId3Preacher(string $tag): Sermon
    {
        $log = MediaProcessingLog::factory()->create([
            'processing_metadata' => [],
            'original_filename' => '2008-03-15-sermon.mp3',
        ]);

        return app(SermonCreationService::class)->createSermon($log, new SermonCreationOptions(
            audioFilePath: 'audio/test.mp3',
            originalFilename: '2008-03-15-sermon.mp3',
            sourceType: SermonSourceType::AudioUpload,
            id3Preacher: $tag,
        ));
    }
}
