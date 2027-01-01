<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\SongScriptureSource;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Models\SongScriptureSuggestionRun;
use App\Services\Song\OpenAiSongScriptureSuggester;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SuggestSongScriptureCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string LYRICS = 'Hidden words that must never reach a log';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'openai.api_key' => 'test-key',
            'openai.service_tier' => 'flex',
            'songs.scripture.suggester.enabled' => true,
        ]);
    }

    #[Test]
    public function it_is_off_by_default_and_makes_no_call(): void
    {
        $defaults = require config_path('songs.php');
        $this->assertFalse($defaults['scripture']['suggester']['enabled']);
        $this->assertFalse($defaults['scripture']['show_suggestions']);

        config(['songs.scripture.suggester.enabled' => false]);
        $this->song();
        OpenAI::fake();

        $this->artisan('songs:suggest-scripture', ['--dry-run' => true])
            ->expectsOutputToContain('switched off')
            ->assertFailed();

        OpenAI::assertNotSent(Chat::class);
    }

    #[Test]
    public function it_saves_real_passages_rejects_the_rest_and_logs_no_words(): void
    {
        Log::spy();
        config(['songs.scripture.suggester.max_per_song' => 2]);
        $song = $this->song();
        OpenAI::fake([$this->answer([
            ['Psalm 23', 0.95], ['Ps 23:1-6', 0.6], ['Hezekiah 4', 0.9], ['John 10:99', 0.9], ['Acts', 0.9],
            ['Psalm 1; Psalm 2', 0.9], ['Romans 8:1', 1.4], ['John 10:11-18', 0.8], ['Hebrews 13:20', 0.3],
        ])]);

        $this->artisan('songs:suggest-scripture')
            ->expectsOutputToContain('2 passages suggested, 7 rejected')
            ->assertSuccessful();

        $this->assertSame(
            [['Psalm 23', 0.95, SongScriptureSource::Ai], ['John 10:11-18', 0.8, SongScriptureSource::Ai]],
            $song->scriptureReferences()->orderBy('id')->get()->map(fn ($row): array => [$row->reference, $row->confidence, $row->source])->all(),
        );
        $run = SongScriptureSuggestionRun::query()->sole();
        $this->assertSame([hash('sha256', self::LYRICS), 'gpt-5.6-luna', 2, 7], [$run->lyrics_hash, $run->model, $run->accepted, $run->rejected]);

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Song scripture suggestions'
            && $context['batch_id'] === $run->batch_id && $context['rejected'] === 7)->once();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'OpenAI chat completion usage'
            && $context['operation'] === 'song_scripture_suggestions' && $context['service_tier'] === 'flex')->once();
        Log::shouldNotHaveReceived('info', fn (string $message, array $context = []): bool => str_contains($message.json_encode($context), 'Hidden words'));
    }

    #[Test]
    public function a_dry_run_shows_answers_and_changes_nothing(): void
    {
        $song = $this->song();
        SongScriptureReference::factory()->passage('Romans 8')->suggested()->create(['song_id' => $song->id]);
        OpenAI::fake([$this->answer([['Psalm 23', 0.95]])]);

        $this->artisan('songs:suggest-scripture', ['--dry-run' => true])
            ->expectsOutputToContain('Psalm 23')
            ->expectsOutputToContain('nothing was saved')
            ->assertSuccessful();

        $this->assertSame(['Romans 8'], $song->scriptureReferences()->pluck('reference')->all());
        $this->assertDatabaseCount('song_scripture_suggestion_runs', 0);
    }

    #[Test]
    public function reading_a_song_again_replaces_its_suggestions_and_never_its_hand_added_passages(): void
    {
        $song = $this->song();
        $curated = [
            SongScriptureReference::factory()->passage('Psalm 23')->create(['song_id' => $song->id]),
            SongScriptureReference::factory()->passage('Romans 8')->create(['song_id' => $song->id]),
        ];
        $before = array_map(fn ($row): array => $row->fresh()->getAttributes(), $curated);
        OpenAI::fake([$this->answer([['Psalm 23', 0.9], ['John 10', 0.7]]), $this->answer([['Psalm 23', 0.8]])]);

        $this->artisan('songs:suggest-scripture', ['--song' => [$song->id]])->assertSuccessful();
        $this->artisan('songs:suggest-scripture', ['--song' => [$song->id]])->assertSuccessful();

        $this->assertSame($before, array_map(fn ($row): array => $row->fresh()->getAttributes(), $curated));
        $this->assertSame([['Psalm 23', 0.8]], $song->scriptureReferences()->where('source', SongScriptureSource::Ai)->get()
            ->map(fn ($row): array => [$row->reference, $row->confidence])->all());
        $this->assertDatabaseCount('song_scripture_suggestion_runs', 1);
    }

    #[Test]
    public function each_song_is_paid_for_once_until_its_words_change(): void
    {
        $changed = $this->song();
        $this->song();
        Song::factory()->create(['lyrics_plain' => null]);
        // Even a song with nothing to suggest is not asked about again.
        OpenAI::fake([$this->answer([]), $this->answer([]), $this->answer([['Psalm 23', 0.9]])]);

        $this->artisan('songs:suggest-scripture')->expectsOutputToContain('read 2 songs')->assertSuccessful();
        $this->artisan('songs:suggest-scripture')->expectsOutputToContain('read 0 songs')->assertSuccessful();

        $changed->update(['lyrics_plain' => 'New words']);
        $this->song();

        $this->artisan('songs:suggest-scripture', ['--stale' => true])->expectsOutputToContain('read 1 songs')->assertSuccessful();
        $this->assertSame(['Psalm 23'], $changed->scriptureReferences()->pluck('reference')->all());
        OpenAI::assertSent(Chat::class, 3);
    }

    #[Test]
    public function the_limit_bounds_the_calls(): void
    {
        $this->song();
        $this->song();
        OpenAI::fake([$this->answer([])]);

        $this->artisan('songs:suggest-scripture', ['--limit' => '1'])->expectsOutputToContain('read 1 songs')->assertSuccessful();
        foreach (['0', '101', 'many'] as $limit) {
            $this->artisan('songs:suggest-scripture', ['--limit' => $limit])->assertFailed();
        }

        OpenAI::assertSent(Chat::class, 1);
    }

    #[Test]
    public function an_unreadable_answer_skips_that_song_and_keeps_its_suggestions(): void
    {
        $first = $this->song();
        $second = $this->song();
        SongScriptureReference::factory()->passage('Romans 8')->suggested()->create(['song_id' => $first->id]);
        OpenAI::fake([
            CreateResponse::fake(['choices' => [['message' => ['content' => 'sorry'], 'finish_reason' => 'stop']]]),
            $this->answer([['Psalm 23', 0.9]]),
        ]);

        $this->artisan('songs:suggest-scripture')->expectsOutputToContain('1 unreadable')->assertSuccessful();

        $this->assertSame(['Romans 8'], $first->scriptureReferences()->pluck('reference')->all());
        $this->assertSame(['Psalm 23'], $second->scriptureReferences()->pluck('reference')->all());
        $this->assertSame([$second->id], SongScriptureSuggestionRun::query()->pluck('song_id')->all());
    }

    #[Test]
    public function a_refused_call_stops_the_batch_and_keeps_what_was_saved(): void
    {
        $first = $this->song();
        $this->song();
        $this->song();
        OpenAI::fake([$this->answer([['Psalm 23', 0.9]]), $this->refusal('rate_limit_exceeded')]);

        $this->artisan('songs:suggest-scripture')->expectsOutputToContain('Stopped early')->assertFailed();

        OpenAI::assertSent(Chat::class, 2);
        $this->assertSame([$first->id], SongScriptureSuggestionRun::query()->pluck('song_id')->all());
    }

    #[Test]
    public function a_full_flex_pool_is_retried_on_the_default_tier(): void
    {
        Log::spy();
        $this->song();
        OpenAI::fake([$this->refusal('flex_unavailable'), $this->answer([['Psalm 23', 0.9]])]);

        $this->artisan('songs:suggest-scripture')->assertSuccessful();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'OpenAI chat completion usage'
            && $context['service_tier'] === 'default')->once();
    }

    #[Test]
    public function a_new_prompt_or_model_makes_a_song_stale(): void
    {
        $song = $this->song();
        SongScriptureSuggestionRun::query()->create([
            'song_id' => $song->id, 'batch_id' => fake()->uuid(), 'accepted' => 0, 'rejected' => 0,
            'lyrics_hash' => OpenAiSongScriptureSuggester::lyricsHash(self::LYRICS),
            'model' => 'an-older-model', 'prompt_version' => OpenAiSongScriptureSuggester::PROMPT_VERSION,
        ]);
        OpenAI::fake([$this->answer([])]);

        $this->artisan('songs:suggest-scripture', ['--stale' => true])->expectsOutputToContain('read 1 songs')->assertSuccessful();
    }

    private function song(): Song
    {
        return Song::factory()->create(['lyrics_plain' => self::LYRICS]);
    }

    /** @param list<array{string, float}> $passages */
    private function answer(array $passages): CreateResponse
    {
        return CreateResponse::fake(['choices' => [[
            'message' => ['content' => json_encode(['passages' => array_map(
                fn (array $passage): array => ['reference' => $passage[0], 'confidence' => $passage[1]],
                $passages,
            )])],
            'finish_reason' => 'stop',
        ]]]);
    }

    private function refusal(string $code): RateLimitException
    {
        return new RateLimitException(new Response(429, [], json_encode(['error' => ['code' => $code]], JSON_THROW_ON_ERROR)));
    }
}
