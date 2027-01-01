<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Services\Scripture\ScriptureReferenceResolver;
use GuzzleHttp\Psr7\Response;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvaluateSongScriptureCommandTest extends TestCase
{
    private string $manifest;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'openai.api_key' => 'test-key',
            'songs.scripture.suggester.enabled' => true,
            'songs.scripture.minimum_confidence' => 0.8,
        ]);
        $this->manifest = (string) tempnam(sys_get_temp_dir(), 'song-scripture-eval-');
        $this->writeManifest([
            $this->entry('A psalm', ['Psalm 23'], ['John 10']),
            $this->entry('A song about grace', [], []),
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->manifest);

        parent::tearDown();
    }

    #[Test]
    public function the_committed_manifest_has_real_passages_and_theme_only_songs(): void
    {
        $songs = json_decode((string) file_get_contents(base_path('tests/Fixtures/SongScriptureEval/manifest.json')), true, flags: JSON_THROW_ON_ERROR)['songs'];
        $resolver = app(ScriptureReferenceResolver::class);

        foreach ($songs as $song) {
            foreach ([...$song['expected'], ...$song['also_allowed']] as $reference) {
                $this->assertCount(1, $resolver->spans($reference), "{$song['title']}: {$reference}");
            }
        }

        $themeOnly = array_filter($songs, fn (array $song): bool => $song['expected'] === []);
        $this->assertGreaterThanOrEqual(5, count($themeOnly));
        $this->assertGreaterThanOrEqual(8, count($songs) - count($themeOnly));

        // The answers a perfect model would give pass, through the default path.
        OpenAI::fake(array_map(fn (array $song): CreateResponse => $this->answer(array_map(
            fn (string $reference): array => [$reference, 0.95],
            $song['expected'],
        )), $songs));
        $this->artisan('songs:evaluate-scripture')->expectsOutputToContain('Passed.')->assertSuccessful();
        OpenAI::assertSent(Chat::class, count($songs));
    }

    /** @return array<string, array{list<array{string, float}>, list<array{string, float}>, string, bool}> */
    public static function scores(): array
    {
        return [
            'all right' => [[['Psalm 23', 0.9]], [], 'Found 1 of 1 expected passages, 0 wrong', true],
            'part of the passage, and a fair extra' => [[['Psalm 23:1-4', 0.9], ['John 10:11', 0.9]], [], 'Found 1 of 1 expected passages, 0 wrong', true],
            'missed' => [[], [], 'Found 0 of 1 expected passages, 0 wrong', false],
            'too unsure to show' => [[['Psalm 23', 0.79]], [], 'Found 0 of 1 expected passages, 0 wrong', false],
            'only the fair extra' => [[['John 10', 0.9]], [], 'Found 0 of 1 expected passages, 0 wrong', false],
            'far too wide' => [[['Psalm 1-150', 0.9]], [], 'Found 0 of 1 expected passages, 1 wrong', false],
            'a shared theme taken for a passage' => [[['Psalm 23', 0.9]], [['Ephesians 2:8', 0.9]], 'Found 1 of 1 expected passages, 1 wrong', false],
            'a theme passage members would not see' => [[['Psalm 23', 0.9]], [['Ephesians 2:8', 0.5]], 'Found 1 of 1 expected passages, 0 wrong', true],
        ];
    }

    /**
     * @param  list<array{string, float}>  $psalm
     * @param  list<array{string, float}>  $grace
     */
    #[Test]
    #[DataProvider('scores')]
    public function it_scores_answers_against_the_manifest(array $psalm, array $grace, string $score, bool $passes): void
    {
        OpenAI::fake([$this->answer($psalm), $this->answer($grace)]);

        $this->artisan('songs:evaluate-scripture', ['--manifest' => $this->manifest])
            ->expectsOutputToContain($score)
            ->assertExitCode($passes ? 0 : 1);
    }

    #[Test]
    public function an_unreadable_answer_never_passes(): void
    {
        OpenAI::fake([$this->answer([['Psalm 23', 0.9]]), CreateResponse::fake(['choices' => [['message' => ['content' => 'sorry'], 'finish_reason' => 'stop']]])]);

        $this->artisan('songs:evaluate-scripture', ['--manifest' => $this->manifest])->expectsOutputToContain('1 unreadable')->assertFailed();
    }

    #[Test]
    public function a_refused_call_stops_the_run(): void
    {
        OpenAI::fake([new RateLimitException(new Response(429, [], '{"error":{"code":"rate_limit_exceeded"}}'))]);

        $this->artisan('songs:evaluate-scripture', ['--manifest' => $this->manifest])->expectsOutputToContain('Stopped early')->assertFailed();

        OpenAI::assertSent(Chat::class, 1);
    }

    #[Test]
    public function it_makes_no_call_when_switched_off_or_when_the_manifest_is_wrong(): void
    {
        OpenAI::fake();

        foreach ([
            [],
            [['title' => 'No words', 'expected' => [], 'also_allowed' => []]],
            [$this->entry('Good', ['Psalm 23'], []), $this->entry('Bad', ['Psalm 151'], [])],
            [['title' => 'No lists', 'lyrics' => 'Words']],
        ] as $songs) {
            $this->writeManifest($songs);
            $this->artisan('songs:evaluate-scripture', ['--manifest' => $this->manifest])->assertFailed();
        }
        $this->artisan('songs:evaluate-scripture', ['--manifest' => '/nowhere.json'])->assertFailed();

        config(['songs.scripture.suggester.enabled' => false]);
        $this->artisan('songs:evaluate-scripture')->expectsOutputToContain('switched off')->assertFailed();

        OpenAI::assertNotSent(Chat::class);
    }

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function entry(string $title, array $expected, array $allowed): array
    {
        return ['title' => $title, 'lyrics' => 'Some words', 'expected' => $expected, 'also_allowed' => $allowed];
    }

    /** @param list<array<string, mixed>> $songs */
    private function writeManifest(array $songs): void
    {
        file_put_contents($this->manifest, json_encode(['songs' => $songs], JSON_THROW_ON_ERROR));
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
}
