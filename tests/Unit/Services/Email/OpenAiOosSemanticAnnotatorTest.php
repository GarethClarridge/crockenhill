<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Email;

use App\Data\OosEmailSourceDocument;
use App\Data\OosSemanticAnnotationResult;
use App\Enums\OosSemanticItemKind;
use App\Services\Email\OosSemanticAnnotationDecoder;
use App\Services\Email\OosSemanticAnnotationPrompt;
use App\Services\Email\OosSemanticAnnotationSchema;
use App\Services\Email\OpenAiOosSemanticAnnotator;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpenAiOosSemanticAnnotatorTest extends TestCase
{
    #[Test]
    public function it_uses_strict_source_keyed_output_and_never_asks_the_model_to_copy_titles(): void
    {
        config()->set('openai.api_key', 'test-key');
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 1);
        OpenAI::fake([CreateResponse::fake([
            'model' => 'gpt-5.6-terra-2026-08-01',
            'choices' => [['message' => ['content' => json_encode([
                'services' => [[
                    'group_id' => 'morning',
                    'proposed_service' => 'morning',
                    'boundary_line_ids' => [1],
                    'uncertainties' => [],
                ]],
                'annotations' => [
                    'L001' => $this->annotation('service_boundary', 'morning'),
                    'L003' => $this->annotation('item', 'morning', 'song'),
                ],
            ])]]],
        ])]);
        $schema = new OosSemanticAnnotationSchema;
        $annotator = new OpenAiOosSemanticAnnotator(
            OpenAI::getFacadeRoot(),
            $schema,
            new OosSemanticAnnotationDecoder($schema),
            new OosSemanticAnnotationPrompt,
        );

        $result = $annotator->annotate(OosEmailSourceDocument::fromContext(
            'Sunday order',
            "Morning\n\nAmazing Grace",
            '2026-08-19',
        ));

        $this->assertSame(OosSemanticItemKind::Song, $result->annotations[3]->itemKind);
        $this->assertSame('gpt-5.6-terra-2026-08-01', $result->telemetry['returned_model']);
        OpenAI::assertSent(Chat::class, function (string $method, array $parameters): bool {
            $format = $parameters['response_format']['json_schema'];
            $encodedSchema = json_encode($format['schema']);

            return $method === 'create'
                && $format['strict'] === true
                && $format['schema']['properties']['annotations']['required'] === ['L001', 'L003']
                && $format['schema']['properties']['annotations']['additionalProperties'] === false
                && ! str_contains((string) $encodedSchema, 'title')
                && str_contains($parameters['messages'][1]['content'], '[L003');
        });
    }

    #[Test]
    public function it_retries_a_truncated_transport_response_without_retrying_semantic_validation(): void
    {
        config()->set('openai.api_key', 'test-key');
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 2);
        config()->set('service-tracking.email_parsing.semantic.retry_delays_ms', [0, 0]);
        OpenAI::fake([
            CreateResponse::fake([
                'choices' => [['finish_reason' => 'length', 'message' => ['content' => '{']]],
            ]),
            CreateResponse::fake([
                'choices' => [['message' => ['content' => json_encode([
                    'services' => [[
                        'group_id' => 'morning',
                        'proposed_service' => 'morning',
                        'boundary_line_ids' => [1],
                        'uncertainties' => [],
                    ]],
                    'annotations' => [
                        'L001' => $this->annotation('service_boundary', 'morning'),
                    ],
                ])]]],
            ]),
        ]);
        $schema = new OosSemanticAnnotationSchema;
        $annotator = new OpenAiOosSemanticAnnotator(
            OpenAI::getFacadeRoot(),
            $schema,
            new OosSemanticAnnotationDecoder($schema),
            new OosSemanticAnnotationPrompt,
        );

        $result = $annotator->annotate(OosEmailSourceDocument::fromContext(
            'Sunday order',
            'Morning',
            '2026-08-19',
        ));

        $this->assertSame('morning', $result->services[0]->groupId);
        OpenAI::assertSent(Chat::class, 2);
    }

    #[Test]
    public function a_full_flex_tier_is_answered_at_the_normal_price_without_using_a_retry(): void
    {
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 1);
        Log::spy();
        OpenAI::fake([$this->flexUnavailable(), $this->answer()]);

        $result = $this->annotateOneLine();

        $this->assertSame(['flex', 'default'], $this->sentTiers());
        $this->assertSame(1, $result->telemetry['attempt']);
        $this->assertSame('default', $result->telemetry['service_tier']);
        $this->assertUsageLoggedOnTier('default');
    }

    #[Test]
    public function a_real_rate_limit_is_retried_on_flex(): void
    {
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 2);
        Log::spy();
        OpenAI::fake([$this->refusal(429, 'rate_limit_exceeded'), $this->answer()]);

        $result = $this->annotateOneLine();

        $this->assertSame(['flex', 'flex'], $this->sentTiers());
        $this->assertSame(2, $result->telemetry['attempt']);
        $this->assertUsageLoggedOnTier('flex');
    }

    #[Test]
    public function a_real_rate_limit_still_fails_once_the_retries_are_spent(): void
    {
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 2);
        OpenAI::fake([$this->refusal(429, 'rate_limit_exceeded'), $this->refusal(429, 'rate_limit_exceeded')]);

        try {
            $this->annotateOneLine();
            $this->fail('A rate limit that outlasts the retries must propagate.');
        } catch (ErrorException $exception) {
            $this->assertSame(429, $exception->getStatusCode());
        }

        $this->assertSame(['flex', 'flex'], $this->sentTiers());
    }

    #[Test]
    public function a_failure_at_the_normal_price_is_still_retried(): void
    {
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 2);
        OpenAI::fake([
            $this->flexUnavailable(),
            $this->refusal(503, 'server_error'),
            $this->flexUnavailable(),
            $this->answer(),
        ]);

        $result = $this->annotateOneLine();

        $this->assertSame(['flex', 'default', 'flex', 'default'], $this->sentTiers());
        $this->assertSame(2, $result->telemetry['attempt']);
    }

    private function annotateOneLine(): OosSemanticAnnotationResult
    {
        config()->set('openai.api_key', 'test-key');
        config()->set('openai.service_tier', 'flex');
        $schema = new OosSemanticAnnotationSchema;

        return (new OpenAiOosSemanticAnnotator(
            OpenAI::getFacadeRoot(),
            $schema,
            new OosSemanticAnnotationDecoder($schema),
            new OosSemanticAnnotationPrompt,
        ))->annotate(OosEmailSourceDocument::fromContext('Sunday order', 'Morning', '2026-08-19'));
    }

    private function answer(): CreateResponse
    {
        return CreateResponse::fake(['choices' => [['message' => ['content' => json_encode([
            'services' => [[
                'group_id' => 'morning',
                'proposed_service' => 'morning',
                'boundary_line_ids' => [1],
                'uncertainties' => [],
            ]],
            'annotations' => ['L001' => $this->annotation('service_boundary', 'morning')],
        ])]]]]);
    }

    /** @return list<string|null> the tier each request asked for, in the order they were sent */
    private function sentTiers(): array
    {
        $tiers = [];
        OpenAI::assertSent(Chat::class, function (string $method, array $parameters) use (&$tiers): bool {
            $tiers[] = $parameters['service_tier'] ?? null;

            return true;
        });

        return $tiers;
    }

    private function assertUsageLoggedOnTier(string $tier): void
    {
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context): bool => $message === 'OpenAI chat completion usage'
                && $context['operation'] === 'oos_semantic_annotation'
                && $context['service_tier'] === $tier,
        )->once();
    }

    private function flexUnavailable(): RateLimitException
    {
        return new RateLimitException(new Response(429, [], json_encode([
            'error' => ['code' => 'flex_unavailable', 'type' => 'resource_unavailable'],
        ], JSON_THROW_ON_ERROR)));
    }

    /** `Retry-After: 0` keeps the retry loop's wait out of the test. */
    private function refusal(int $status, string $code): ErrorException
    {
        return new ErrorException(
            ['message' => 'Refused.', 'type' => 'error', 'code' => $code],
            new Response($status, ['Retry-After' => '0']),
        );
    }

    /** @return array<string, mixed> */
    private function annotation(string $role, ?string $group, ?string $kind = null): array
    {
        return [
            'role' => $role,
            'service_group_id' => $group,
            'item_kind' => $kind,
            'continuation_target_line_id' => null,
            'uncertainty' => null,
            'shared_service_group_ids' => [],
            'boundary_also_item' => false,
        ];
    }
}
