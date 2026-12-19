<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceOccasion;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Services\ChurchService\Structure\OpenAiServiceStructureService;
use App\Services\ChurchService\Structure\ServiceStructureEvaluationTelemetry;
use App\Services\Media\Audio\AudioTimeline;
use Illuminate\Support\Facades\Config;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

class OpenAiServiceStructureServiceTest extends TestCase
{
    private OpenAiServiceStructureService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.analysis.openai_api_key', 'test-key');
        Config::set('media-processing.service_structure.model', 'gpt-5.6-sol');
        Config::set('media-processing.service_structure.reasoning_effort', 'medium');
        Config::set('openai.service_tier', 'flex');

        $this->service = new OpenAiServiceStructureService;
    }

    #[Test]
    public function it_detects_a_structure_from_a_valid_response(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sections' => [
                                [
                                    'type' => 'welcome',
                                    'title' => 'Welcome',
                                    'start_time' => 0.0,
                                    'end_time' => 60.0,
                                    'confidence' => 0.95,
                                    'oos_item_id' => 1,
                                    'song_title' => null,
                                    'reading_reference' => null,
                                    'sermon_reference' => null,
                                    'summary' => 'The service opens with a welcome to the congregation.',
                                    'notes' => [],
                                ],
                                [
                                    'type' => 'sermon',
                                    'title' => 'The faithfulness of God',
                                    'start_time' => 430.0,
                                    'end_time' => 2200.0,
                                    'confidence' => 0.97,
                                    'oos_item_id' => 4,
                                    'song_title' => null,
                                    'reading_reference' => null,
                                    'sermon_reference' => 'Joshua 1:1-9',
                                    'summary' => 'The sermon explains God’s faithfulness from Joshua chapter one.',
                                    'notes' => ['Single expository block.'],
                                ],
                            ],
                            'summary' => 'The service welcomes the congregation and teaches from Joshua chapter one.',
                            'notices' => [[
                                'title' => 'Holiday club',
                                'details' => 'Registration opens next week.',
                            ]],
                            'chapter_markers' => [[
                                'title' => 'Welcome',
                                'start_time' => 0.0,
                                'end_time' => 60.0,
                            ], [
                                'title' => 'Sermon',
                                'start_time' => 430.0,
                                'end_time' => 2200.0,
                            ]],
                            'notes' => ['Clean detection.'],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $structure = $this->service->detect($this->transcript(), $this->oosItems(), 'proc-1');

        $this->assertCount(2, $structure->sections);
        $this->assertSame(ServiceSectionType::Welcome, $structure->sections[0]->type);
        $this->assertSame(ServiceSectionType::Sermon, $structure->sections[1]->type);
        $this->assertSame(4, $structure->sections[1]->oosItemId);
        $this->assertSame('The sermon explains God’s faithfulness from Joshua chapter one.', $structure->sections[1]->summary);
        $this->assertSame('The service welcomes the congregation and teaches from Joshua chapter one.', $structure->summary);
        $this->assertSame([
            ['title' => 'Holiday club', 'details' => 'Registration opens next week.'],
        ], $structure->notices);
        $this->assertCount(2, $structure->chapterMarkers);
        $this->assertSame(['Clean detection.'], $structure->notes);
        $this->assertSame('gpt-5.6-sol', $structure->model);
        OpenAI::assertSent(Chat::class, function (string $method, array $parameters): bool {
            return $method === 'create'
                && $parameters['model'] === 'gpt-5.6-sol'
                && $parameters['service_tier'] === 'flex'
                && $parameters['reasoning_effort'] === 'medium'
                && ! array_key_exists('temperature', $parameters);
        });
    }

    #[Test]
    public function it_records_usage_into_an_injected_evaluation_telemetry(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sections' => [[
                                'type' => 'welcome',
                                'title' => 'Welcome',
                                'start_time' => 0.0,
                                'end_time' => 60.0,
                                'confidence' => 0.95,
                                'oos_item_id' => 1,
                                'song_title' => null,
                                'reading_reference' => null,
                                'sermon_reference' => null,
                                'summary' => null,
                                'notes' => [],
                            ]],
                            'summary' => null,
                            'notices' => [],
                            'chapter_markers' => [],
                            'notes' => [],
                        ]),
                    ],
                ]],
                'usage' => [
                    'prompt_tokens' => 3000,
                    'completion_tokens' => 400,
                    'total_tokens' => 3400,
                ],
            ]),
        ]);

        $telemetry = new ServiceStructureEvaluationTelemetry;
        $service = new OpenAiServiceStructureService($telemetry);

        $service->detect($this->transcript(), $this->oosItems());

        $this->assertSame([
            'input_tokens' => 3000,
            'cached_input_tokens' => 0,
            'output_tokens' => 400,
            'reasoning_tokens' => 0,
            'total_tokens' => 3400,
        ], $telemetry->take());
    }

    #[Test]
    public function it_throws_on_malformed_json(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => ['content' => 'this is not JSON {'],
                ]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to decode');

        $this->service->detect($this->transcript(), $this->oosItems());
    }

    #[Test]
    public function it_throws_when_sections_are_missing(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => ['content' => json_encode(['notes' => []])],
                ]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not include sections');

        $this->service->detect($this->transcript(), $this->oosItems());
    }

    #[Test]
    public function it_throws_on_an_empty_response(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => ['content' => ''],
                ]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty response');

        $this->service->detect($this->transcript(), $this->oosItems());
    }

    #[Test]
    public function it_normalises_an_unknown_section_type_to_other_with_a_review_flag(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sections' => [[
                                'type' => 'liturgical_response',
                                'title' => null,
                                'start_time' => 0.0,
                                'end_time' => 90.0,
                                'confidence' => 0.7,
                                'oos_item_id' => null,
                                'song_title' => null,
                                'reading_reference' => null,
                                'notes' => [],
                            ]],
                            'notes' => [],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $structure = $this->service->detect($this->transcript(), $this->oosItems());

        $this->assertSame(ServiceSectionType::Other, $structure->sections[0]->type);
        $this->assertContains(
            ServiceStructureSection::REVIEW_FLAG_UNKNOWN_TYPE,
            $structure->sections[0]->reviewFlags
        );
    }

    #[Test]
    public function it_throws_when_no_usable_sections_remain(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sections' => [['type' => 'sermon', 'start_time' => 'later', 'end_time' => 'eventually']],
                            'notes' => [],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no usable sections');

        $this->service->detect($this->transcript(), $this->oosItems());
    }

    #[Test]
    public function it_rejects_a_missing_api_key(): void
    {
        Config::set('media-processing.analysis.openai_api_key', null);
        Config::set('openai.api_key', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API key');

        $this->service->detect($this->transcript(), $this->oosItems());
    }

    #[Test]
    public function it_rejects_an_empty_transcript(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty transcript');

        $this->service->detect(
            ChurchServiceTranscript::fromCues([], 0.0, ChurchServiceTranscript::SOURCE_MOCK),
            $this->oosItems()
        );
    }

    #[Test]
    public function the_prompt_carries_oos_ids_cue_timestamps_and_the_invariant_rules(): void
    {
        $prompt = $this->service->buildPrompt($this->transcript(), $this->oosItems());

        // The user message must ground the model in the OoS ids and cue timings.
        $this->assertStringContainsString('id 1 | position 1 | type welcome', $prompt['user']);
        $this->assertStringContainsString('id 4 | position 4 | type sermon | title "The faithfulness of God"', $prompt['user']);
        $this->assertStringContainsString('[0-30] Good morning everyone and a warm welcome.', $prompt['user']);
        $this->assertStringContainsString('[430-460] Please turn with me to Joshua chapter one.', $prompt['user']);
        $this->assertStringContainsString('([start-end] in seconds into the recording', $prompt['user']);
        $this->assertStringContainsString('Recording duration: 2400 seconds', $prompt['user']);

        // The system message must state every structural invariant the
        // deterministic gate depends on.
        $this->assertStringContainsString('Do NOT invent sections', $prompt['system']);
        $this->assertStringContainsString('AT MOST ONCE', $prompt['system']);
        $this->assertStringContainsString('Items of the SAME type (e.g. two songs) are usually performed in their planned', $prompt['system']);
        $this->assertStringContainsString('genuinely matches rather than dropping either', $prompt['system']);
        $this->assertStringContainsString('DIFFERENT types may legitimately be performed in a different', $prompt['system']);
        $this->assertStringContainsString('shorter than 15 seconds', $prompt['system']);
        $this->assertStringContainsString('exactly ONE primary sermon', $prompt['system']);
        $this->assertStringContainsString('ONE section', $prompt['system']);
        $this->assertStringContainsString('Label a section short_talk when it is a substantial spoken item that is not the sermon', $prompt['system']);
        $this->assertStringContainsString('ONE short_talk section even when the speaker prays', $prompt['system']);
        $this->assertStringContainsString('Do not use it for an ordinance', $prompt['system']);
        $this->assertStringContainsString('A time of sharing and prayer', $prompt['system']);
        $this->assertStringContainsString('use short_talk and link the matching family slot', $prompt['system']);
        $this->assertStringContainsString('A brief song introduction or announcement alone does not establish a talk', $prompt['system']);
        $this->assertStringContainsString('is prayer, not short_talk', $prompt['system']);
        $this->assertStringContainsString('A baptism is never inside a song section', $prompt['system']);
        $this->assertStringContainsString('each baptism is its own other section', $prompt['system']);
        $this->assertStringContainsString('Propose childrens_talk ONLY with structural cues', $prompt['system']);
        $this->assertStringContainsString('partner_update when a named mission, society or partner presents its work', $prompt['system']);
        $this->assertStringContainsString('that prayer belongs INSIDE the sermon section', $prompt['system']);
        $this->assertStringContainsString('sermon_reference', $prompt['system']);
        $this->assertStringContainsString('summary: a faithful one-sentence summary', $prompt['system']);
        $this->assertStringContainsString('notices contains one entry per distinct announcement', $prompt['system']);
        $this->assertStringContainsString('chapter_markers are the significant, listener-friendly sections', $prompt['system']);
        $this->assertStringContainsString('MUST come from the supplied cue', $prompt['system']);
        $this->assertStringContainsString('British English', $prompt['system']);
    }

    /**
     * 1304: music 145–215, a reading over the song's outro 215–220 (speech and music), the
     * reading, then the next song 265–360. A short music blip and a lone short mixed span
     * elsewhere are noise and are left out.
     */
    #[Test]
    public function the_prompt_shows_music_spans_and_the_mixed_spans_touching_them(): void
    {
        $timeline = AudioTimeline::fromJson(AudioTimelineFixture::json([
            [145, 215, 0.9, 0.1],
            [215, 220, 0.7, 0.7],
            [220, 265, 0.05, 0.9],
            [265, 360, 0.9, 0.2],
            [600, 610, 0.9, 0.1],
            [900, 905, 0.7, 0.7],
        ], 2400.0));

        $prompt = $this->service->buildPrompt($this->transcript(), $this->oosItems(), [], $timeline);

        $this->assertStringContainsString(implode("\n", [
            'Sound classification (5 s windows, from the audio, independent of the transcript):',
            '- music 145-215',
            '- speech+music 215-220',
            '- music 265-360',
            'Timestamped transcript',
        ]), $prompt['user']);
        $this->assertStringNotContainsString('600-610', $prompt['user']);
        $this->assertStringNotContainsString('900-905', $prompt['user']);
        $this->assertLessThan(
            strpos($prompt['user'], 'Sound classification'),
            strpos($prompt['user'], 'Planned order of service'),
            'The sound classification follows the order of service.',
        );
    }

    #[Test]
    public function the_prompt_says_when_no_music_was_heard(): void
    {
        $timeline = AudioTimeline::fromJson(AudioTimelineFixture::json([[0, 2400, 0.05, 0.9]], 2400.0));

        $prompt = $this->service->buildPrompt($this->transcript(), $this->oosItems(), [], $timeline);

        $this->assertStringContainsString('- no music span of 15 s or more', $prompt['user']);
    }

    #[Test]
    public function the_system_prompt_reads_music_as_a_sung_item_and_pre_service_music_as_other(): void
    {
        $system = $this->service->buildPrompt($this->transcript(), $this->oosItems())['system'];

        $this->assertStringContainsString('A music span inside the service is a sung item, including any', $system);
        $this->assertStringContainsString('is unheard singing, not speech', $system);
        $this->assertStringContainsString('Music before the first spoken item of the service is pre-service music', $system);
    }

    /**
     * The splits and merges the operator ruled unacceptable (2026-09-28): 936 and 1356 split a
     * talk around a passage its speaker read, 1311 merged three people's testimonies, and 1028's
     * mission focus disappeared into the prayer after it.
     */
    #[Test]
    public function the_system_prompt_keeps_a_talk_whole_and_each_testimony_separate(): void
    {
        $system = $this->service->buildPrompt($this->transcript(), $this->oosItems())['system'];

        $this->assertStringContainsString('reads a Bible passage inside it', $system);
        $this->assertStringContainsString('belongs to the talk, not to a separate bible_reading', $system);
        $this->assertStringContainsString("Each person's testimony is its own short_talk", $system);
        // The first draws over-applied the rule: 1050's preacher read 1 Peter 4 into the sermon.
        // 964's Deuteronomy 6 reading, once cited here as read after the talk had ended, was ruled
        // part of the talk in canary 9; gpt-5.6 still splits it, which the ensemble asks (decision 20).
        $this->assertStringContainsString("This applies only to short talks: a sermon's Bible reading is always its", $system);
        $this->assertStringContainsString('own bible_reading section, even when the preacher reads it', $system);
        $this->assertStringContainsString('concluded is its own bible_reading section, even when the same person reads it', $system);
        $this->assertStringContainsString('end the talk where the prayer begins', $system);
    }

    #[Test]
    public function the_prompt_states_when_no_oos_is_available(): void
    {
        $prompt = $this->service->buildPrompt($this->transcript(), []);

        $this->assertStringContainsString('No order of service is available', $prompt['user']);
        $this->assertStringContainsString('every oos_item_id must be null', $prompt['user']);
    }

    /**
     * D1: the projection could always notice a service with no sermon — the
     * system prompt has always licensed it — but had no way to say so, so the
     * 2024-02-11 evening's finding landed in free-text notes where nothing read
     * it. The schema now carries the assertion, and the run honours it.
     */
    #[Test]
    public function it_carries_a_structured_sermon_absence_assertion(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sections' => [[
                                'type' => 'other',
                                'title' => 'Operation Forgiveness presentation',
                                'start_time' => 474.0,
                                'end_time' => 3421.0,
                                'confidence' => 0.93,
                                'oos_item_id' => null,
                                'song_title' => null,
                                'reading_reference' => null,
                                'sermon_reference' => null,
                                'summary' => 'A visiting mission describes its work among young people.',
                                'notes' => [],
                            ]],
                            'summary' => 'A mission presentation evening.',
                            'notices' => [],
                            'chapter_markers' => [],
                            'notes' => [],
                            'sermon_absence' => [
                                'occasion' => 'mission_presentation',
                                'explanation' => 'A visiting mission presented its work in place of the sermon.',
                            ],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $structure = $this->service->detect($this->transcript(), $this->oosItems(), 'proc-absence');

        $this->assertTrue($structure->assertsSermonAbsence());
        $this->assertSame(ServiceOccasion::MissionPresentation, $structure->sermonAbsence?->occasion);

        OpenAI::assertSent(Chat::class, function (string $method, array $parameters): bool {
            $schema = $parameters['response_format']['json_schema']['schema'];

            return in_array('sermon_absence', $schema['required'], true)
                && $schema['properties']['sermon_absence']['type'] === ['object', 'null']
                && $schema['properties']['sermon_absence']['required'] === ['occasion', 'explanation']
                && in_array(null, $schema['properties']['sermon_absence']['properties']['occasion']['enum'], true)
                && in_array('carol_service', $schema['properties']['sermon_absence']['properties']['occasion']['enum'], true);
        });
    }

    #[Test]
    public function the_schema_asks_for_a_nullable_non_sermon_talk_type_on_every_section(): void
    {
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sections' => [[
                                'type' => 'short_talk',
                                'title' => 'Mission update',
                                'start_time' => 474.0,
                                'end_time' => 900.0,
                                'confidence' => 0.9,
                                'oos_item_id' => null,
                                'song_title' => null,
                                'reading_reference' => null,
                                'sermon_reference' => null,
                                'talk_type' => 'partner_update',
                                'summary' => null,
                                'notes' => [],
                            ]],
                            'summary' => null,
                            'notices' => [],
                            'chapter_markers' => [],
                            'notes' => [],
                            'sermon_absence' => null,
                        ]),
                    ],
                ]],
            ]),
        ]);

        $structure = $this->service->detect($this->transcript(), $this->oosItems(), 'proc-talk-type');

        $this->assertSame(TalkType::PartnerUpdate, $structure->sections[0]->talkType);

        OpenAI::assertSent(Chat::class, function (string $method, array $parameters): bool {
            $section = $parameters['response_format']['json_schema']['schema']['properties']['sections']['items'];

            return in_array('talk_type', $section['required'], true)
                && $section['properties']['talk_type']['enum'] === ['childrens_talk', 'partner_update', 'testimony', null]
                && in_array('short_talk', $section['properties']['type']['enum'], true)
                && ! in_array('childrens_talk', $section['properties']['type']['enum'], true);
        });
    }

    private function transcript(): ChurchServiceTranscript
    {
        return ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'Good morning everyone and a warm welcome.'],
            ['start' => 430.0, 'end' => 460.0, 'text' => 'Please turn with me to Joshua chapter one.'],
        ], 2400.0, ChurchServiceTranscript::SOURCE_MOCK);
    }

    /**
     * @return array<int, array{id: int, position: int, type: string, title: ?string, song_id: ?int}>
     */
    private function oosItems(): array
    {
        return [
            ['id' => 1, 'position' => 1, 'type' => 'welcome', 'title' => 'Welcome', 'song_id' => null],
            ['id' => 2, 'position' => 2, 'type' => 'song', 'title' => 'Praise My Soul', 'song_id' => 9],
            ['id' => 3, 'position' => 3, 'type' => 'bible_reading', 'title' => 'Joshua 1:1-9', 'song_id' => null],
            ['id' => 4, 'position' => 4, 'type' => 'sermon', 'title' => 'The faithfulness of God', 'song_id' => null],
        ];
    }
}
