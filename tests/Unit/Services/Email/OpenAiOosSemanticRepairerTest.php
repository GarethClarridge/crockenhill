<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Email;

use App\Data\OosCandidateService;
use App\Data\OosEmailSourceDocument;
use App\Data\OosSemanticAnnotationPatch;
use App\Data\OosSemanticAnnotationResult;
use App\Data\OosSemanticFinding;
use App\Data\OosSemanticLineAnnotation;
use App\Enums\OosSemanticItemKind;
use App\Enums\OosSemanticRole;
use App\Services\Email\OosSemanticAnnotationDecoder;
use App\Services\Email\OosSemanticAnnotationSchema;
use App\Services\Email\OpenAiOosSemanticRepairer;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpenAiOosSemanticRepairerTest extends TestCase
{
    #[Test]
    public function it_retains_returned_model_usage_and_latency_with_the_patch(): void
    {
        config()->set('openai.api_key', 'test-key');
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 1);
        OpenAI::fake([CreateResponse::fake([
            'model' => 'gpt-5.6-terra-2026-08-01',
            'choices' => [['message' => ['content' => json_encode([
                'annotations' => [
                    'L002' => $this->annotation('item', 'morning', 'song'),
                ],
            ])]]],
            'usage' => [
                'prompt_tokens' => 120,
                'completion_tokens' => 30,
                'total_tokens' => 150,
            ],
        ])]);
        $source = OosEmailSourceDocument::fromContext(
            'Sunday order',
            "Morning service\nAmazing Grace",
            '2026-08-19',
        );
        $annotations = new OosSemanticAnnotationResult(
            [new OosCandidateService('morning', 'morning', [1])],
            [
                1 => new OosSemanticLineAnnotation(1, OosSemanticRole::ServiceBoundary, 'morning', null, null, null),
                2 => new OosSemanticLineAnnotation(2, OosSemanticRole::OtherContext, 'morning', OosSemanticItemKind::Song, null, null),
            ],
        );
        $schema = new OosSemanticAnnotationSchema;
        $repairer = new OpenAiOosSemanticRepairer(
            OpenAI::getFacadeRoot(),
            $schema,
            new OosSemanticAnnotationDecoder($schema),
        );

        $patch = $repairer->repair($source, $annotations, [
            new OosSemanticFinding('non_item_has_kind', 'Item kind requires item role.', [2], ['role']),
        ]);

        $this->assertSame(OosSemanticRole::Item, $patch->replacements[2]->role);
        $this->assertSame('gpt-5.6-terra-2026-08-01', $patch->telemetry['returned_model']);
        $this->assertSame(1, $patch->telemetry['attempt']);
        $this->assertSame(150, $patch->telemetry['usage']['total_tokens']);
        $this->assertIsInt($patch->telemetry['latency_ms']);
    }

    #[Test]
    public function a_full_flex_tier_is_answered_at_the_normal_price_without_using_a_retry(): void
    {
        config()->set('service-tracking.email_parsing.semantic.transport_attempts', 1);
        Log::spy();
        OpenAI::fake([$this->flexUnavailable(), $this->answer()]);

        $result = $this->repairOneLine();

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

        $result = $this->repairOneLine();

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
            $this->repairOneLine();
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

        $result = $this->repairOneLine();

        $this->assertSame(['flex', 'default', 'flex', 'default'], $this->sentTiers());
        $this->assertSame(2, $result->telemetry['attempt']);
    }

    private function repairOneLine(): OosSemanticAnnotationPatch
    {
        config()->set('openai.api_key', 'test-key');
        config()->set('openai.service_tier', 'flex');
        $schema = new OosSemanticAnnotationSchema;

        return (new OpenAiOosSemanticRepairer(
            OpenAI::getFacadeRoot(),
            $schema,
            new OosSemanticAnnotationDecoder($schema),
        ))->repair(
            OosEmailSourceDocument::fromContext('Sunday order', "Morning service\nAmazing Grace", '2026-08-19'),
            new OosSemanticAnnotationResult(
                [new OosCandidateService('morning', 'morning', [1])],
                [
                    1 => new OosSemanticLineAnnotation(1, OosSemanticRole::ServiceBoundary, 'morning', null, null, null),
                    2 => new OosSemanticLineAnnotation(2, OosSemanticRole::OtherContext, 'morning', OosSemanticItemKind::Song, null, null),
                ],
            ),
            [new OosSemanticFinding('non_item_has_kind', 'Item kind requires item role.', [2], ['role'])],
        );
    }

    private function answer(): CreateResponse
    {
        return CreateResponse::fake(['choices' => [['message' => ['content' => json_encode([
            'annotations' => ['L002' => $this->annotation('item', 'morning', 'song')],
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
                && $context['operation'] === 'oos_semantic_annotation_repair'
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
