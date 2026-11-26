<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Services\Preacher\ScriptSpeakerIdentificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmbedSpeakerVoicesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string EMBEDDED = '{"embedding":[0.6,0.8],"duration_used":300.0,"window_count":5,"audible_share":0.98}';

    private string $archive;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('historic_quarantine');
        Storage::fake('staging');
        config([
            'media-processing.storage.sermon_disk' => 'staging',
            'media-processing.speaker_identification.ecapa_script_path' => base_path('scripts/extract_ecapa_embedding.py'),
        ]);
        $this->archive = storage_path('framework/testing/speaker-archive-'.bin2hex(random_bytes(6)));
        mkdir($this->archive.'/sermons/audio', 0700, true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->archive.'/sermons/audio/*') ?: []);
        @rmdir($this->archive.'/sermons/audio');
        @rmdir($this->archive.'/sermons');
        @rmdir($this->archive);
        parent::tearDown();
    }

    #[Test]
    public function a_preview_runs_nothing_and_writes_nothing(): void
    {
        $this->sermonOnDisk('historic_quarantine', 'sermons/audio/a.mp3', 'audio a');
        Process::fake();

        $this->artisan('speakers:embed')->expectsOutputToContain('Preview only')->assertSuccessful();

        Process::assertNothingRan();
        $this->assertSame(0, SpeakerEmbedding::query()->count());
    }

    #[Test]
    public function apply_stores_the_embedding_with_its_audio_hash_and_encoder_version(): void
    {
        $sermon = $this->sermonOnDisk('historic_quarantine', 'sermons/audio/a.mp3', 'audio a');
        Process::fake(['*' => Process::result(self::EMBEDDED)]);

        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();

        $row = SpeakerEmbedding::query()->sole();
        $this->assertSame($sermon->id, $row->sermon_id);
        $this->assertSame(EcapaSpeakerIdentificationService::MODEL_VERSION, $row->model_version);
        $this->assertSame(hash('sha256', 'audio a'), $row->audio_sha256);
        $this->assertSame(SpeakerEmbedding::STATUS_EMBEDDED, $row->status);
        $this->assertSame([0.6, 0.8], $row->embedding);
        $this->assertSame(5, $row->window_count);
    }

    #[Test]
    public function unchanged_audio_is_not_embedded_again_but_replaced_audio_is(): void
    {
        $this->sermonOnDisk('historic_quarantine', 'sermons/audio/a.mp3', 'audio a');
        Process::fake(['*' => Process::result(self::EMBEDDED)]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();

        Process::fake(['*' => Process::result(output: '', errorOutput: 'must not run', exitCode: 1)]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();
        $this->assertSame(SpeakerEmbedding::STATUS_EMBEDDED, SpeakerEmbedding::query()->sole()->status);

        Storage::disk('historic_quarantine')->put('sermons/audio/a.mp3', 'replacement audio');
        Process::fake(['*' => Process::result('{"embedding":[1.0,0.0],"duration_used":300.0,"window_count":5,"audible_share":0.98}')]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();

        $row = SpeakerEmbedding::query()->sole();
        $this->assertSame(hash('sha256', 'replacement audio'), $row->audio_sha256);
        $this->assertSame([1.0, 0.0], $row->embedding);
    }

    #[Test]
    public function an_embedding_with_no_measured_audible_share_is_made_again(): void
    {
        $this->sermonOnDisk('historic_quarantine', 'sermons/audio/a.mp3', 'audio a');
        Process::fake(['*' => Process::result('{"embedding":[0.6,0.8],"duration_used":300.0,"window_count":5}')]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();
        $this->assertNull(SpeakerEmbedding::query()->sole()->audible_share);

        Process::fake(['*' => Process::result('{"embedding":[0.6,0.8],"duration_used":300.0,"window_count":5,"audible_share":0.83}')]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();

        $this->assertSame(0.83, SpeakerEmbedding::query()->sole()->audible_share);
    }

    #[Test]
    public function too_little_audio_is_stored_as_its_own_outcome_without_an_embedding(): void
    {
        $this->sermonOnDisk('historic_quarantine', 'sermons/audio/a.mp3', 'audio a');
        Process::fake(['*' => Process::result(output: '', errorOutput: 'insufficient_audio: 8s', exitCode: ScriptSpeakerIdentificationService::EXIT_INSUFFICIENT_AUDIO)]);

        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();

        $row = SpeakerEmbedding::query()->sole();
        $this->assertSame(SpeakerEmbedding::STATUS_INSUFFICIENT_AUDIO, $row->status);
        $this->assertNull($row->embedding);
    }

    #[Test]
    public function a_failed_extraction_fails_the_command_and_is_retried_next_time(): void
    {
        $this->sermonOnDisk('historic_quarantine', 'sermons/audio/a.mp3', 'audio a');
        Process::fake(['*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1)]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertFailed();
        $this->assertSame(SpeakerEmbedding::STATUS_FAILED, SpeakerEmbedding::query()->sole()->status);

        Process::fake(['*' => Process::result(self::EMBEDDED)]);
        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();
        $this->assertSame(SpeakerEmbedding::STATUS_EMBEDDED, SpeakerEmbedding::query()->sole()->status);
    }

    #[Test]
    public function audio_missing_from_its_disks_is_read_from_the_archive_root(): void
    {
        $sermon = Sermon::factory()->create(['audio_file_path' => 'sermons/audio/old.mp3', 'asset_disk' => null]);
        file_put_contents($this->archive.'/sermons/audio/old.mp3', 'archive audio');
        Process::fake(['*' => Process::result(self::EMBEDDED)]);

        $this->artisan('speakers:embed', ['--apply' => true, '--archive-root' => $this->archive])->assertSuccessful();

        $this->assertSame(hash('sha256', 'archive audio'), SpeakerEmbedding::query()->where('sermon_id', $sermon->id)->sole()->audio_sha256);
        Process::assertRan(fn ($process): bool => in_array($this->archive.'/sermons/audio/old.mp3', $process->command, true));
    }

    #[Test]
    public function a_sermon_with_no_audio_anywhere_is_counted_and_skipped(): void
    {
        Sermon::factory()->create(['audio_file_path' => 'sermons/audio/gone.mp3', 'asset_disk' => null]);
        Process::fake();

        $this->artisan('speakers:embed', ['--apply' => true])->assertSuccessful();

        Process::assertNothingRan();
        $this->assertSame(0, SpeakerEmbedding::query()->count());
    }

    #[Test]
    public function shards_split_the_sermons_without_overlap(): void
    {
        $sermons = collect(range(1, 4))->map(fn (int $n): Sermon => $this->sermonOnDisk('historic_quarantine', "sermons/audio/{$n}.mp3", "audio {$n}"));
        Process::fake(['*' => Process::result(self::EMBEDDED)]);

        $this->artisan('speakers:embed', ['--apply' => true, '--shard' => '0/2'])->assertSuccessful();
        $first = SpeakerEmbedding::query()->pluck('sermon_id')->all();
        $this->artisan('speakers:embed', ['--apply' => true, '--shard' => '1/2'])->assertSuccessful();

        $this->assertCount(2, $first);
        $this->assertEqualsCanonicalizing($sermons->pluck('id')->all(), SpeakerEmbedding::query()->pluck('sermon_id')->all());
        $this->artisan('speakers:embed', ['--shard' => '2/2'])->assertFailed();
    }

    private function sermonOnDisk(string $disk, string $path, string $contents): Sermon
    {
        Storage::disk($disk)->put($path, $contents);

        return Sermon::factory()->create(['audio_file_path' => $path, 'asset_disk' => $disk]);
    }
}
