<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Contracts\SpeakerNameExtractor;
use App\Data\SpeakerNameDocument;
use App\Data\SpeakerNameReading;
use App\Support\OpenAiChatPayload;
use App\Support\OpenAiFlexFallback;
use App\Support\OpenAiUsageLogger;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use RuntimeException;
use TypeError;

/**
 * Reads named speakers from a service document with a model (W12 step 3, P9).
 *
 * The model returns names exactly as written or said, a role, which service the words refer
 * to, and a verbatim quote. {@see self::validated()} drops any mention whose quote is not in
 * the passage it cites, so a stored mention is always something the document says; a name
 * the model supplied from its own knowledge cannot get through.
 *
 * Provider failures are not swallowed: a genuine 429 propagates for the caller to back off.
 * Only a `flex_unavailable` refusal changes tier, through {@see OpenAiFlexFallback}.
 */
class OpenAiSpeakerNameExtractor implements SpeakerNameExtractor
{
    public const string PROMPT_VERSION = 'speaker-names-prompt-3';

    public const string SCHEMA_VERSION = 'speaker-names-schema-2';

    public const string OPERATION = 'speaker_name_extraction';

    /** @var list<string> */
    public const array ROLES = ['preaching', 'childrens_talk', 'other_talk', 'leading', 'other'];

    /** @var list<string> */
    public const array SERVICE_REFERENCES = [
        'this_service', 'this_morning', 'this_evening',
        'next_sunday', 'next_sunday_morning', 'next_sunday_evening',
        'last_sunday', 'last_sunday_morning', 'last_sunday_evening',
        'another_date', 'unclear',
    ];

    private const int MAX_MENTIONS = 20;

    private const int MAX_NAME_LENGTH = 120;

    private const int MAX_QUOTE_LENGTH = 400;

    public function read(SpeakerNameDocument $document): SpeakerNameReading
    {
        if (empty(config('media-processing.analysis.openai_api_key') ?? config('openai.api_key'))) {
            throw new RuntimeException('OpenAI API key not configured for speaker-name extraction.');
        }

        $model = (string) config('media-processing.speaker_names.model', 'gpt-5.6-luna');
        $effort = (string) config('media-processing.speaker_names.reasoning_effort', 'low');
        $provenance = ['model' => $model, 'reasoning_effort' => $effort,
            'prompt_version' => self::PROMPT_VERSION, 'schema_version' => self::SCHEMA_VERSION];

        try {
            $tiered = OpenAiFlexFallback::send(
                OpenAiChatPayload::forModel([
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $this->systemPrompt()],
                        ['role' => 'user', 'content' => $this->userPrompt($document)],
                    ],
                    'response_format' => $this->responseFormat(),
                    'service_tier' => config('openai.service_tier'),
                    'temperature' => 0.1,
                    'max_completion_tokens' => (int) config('media-processing.speaker_names.max_completion_tokens', 6000),
                ], reasoningEffort: $effort),
                static fn (array $payload): CreateResponse => OpenAI::chat()->create($payload),
                self::OPERATION,
            );
        } catch (TypeError $exception) {
            return SpeakerNameReading::failed('The provider response could not be read.', [
                ...$provenance, 'error' => $exception::class.': '.$exception->getMessage(),
            ]);
        }

        $response = $tiered->response;
        OpenAiUsageLogger::log($response, self::OPERATION, $model, null, $effort, $tiered->serviceTier);

        $choice = $response->choices[0] ?? null;
        $provenance += [
            'response_model' => $response->model,
            'service_tier' => $tiered->serviceTier,
            'fell_back_from_flex' => $tiered->fellBackFromFlex,
            'finish_reason' => $choice?->finishReason,
        ];

        if ($choice === null) {
            return SpeakerNameReading::failed('The provider returned no choice.', $provenance);
        }
        if (in_array($choice->finishReason, ['length', 'content_filter'], true)) {
            return SpeakerNameReading::failed("The response stopped early ({$choice->finishReason}).", $provenance);
        }
        $content = $choice->message->content;
        if (! is_string($content) || trim($content) === '') {
            return SpeakerNameReading::failed('The provider returned an empty or refused response.', $provenance);
        }

        return $this->validated($content, $document, $provenance);
    }

    public function systemPrompt(): string
    {
        return <<<'TEXT'
You read passages from ONE Baptist church service document (a transcript of spoken parts of the service,
or the order-of-service email) and list every PERSON the passages name as speaking in one of THIS church's
services: preaching, giving the children's or family talk, giving another talk (a testimony, a report or
update), or leading.
You only record what the passages say. You never decide who actually preached, and a person checks
everything. Use British English.

For each mention give:
- "name": the name exactly as written or said ("Andrew W", "Malcolm", "Pastor Mark", "Terry Bear").
  Never expand, correct or complete a name from your own knowledge.
- "role": preaching | childrens_talk | other_talk | leading | other.
- "service_reference": which service the words are about, relative to THIS document:
  this_service (the service the document is for), this_morning, this_evening, next_sunday,
  next_sunday_morning, next_sunday_evening, last_sunday, last_sunday_morning, last_sunday_evening,
  another_date, unclear.
  "Next Sunday Andrew will be preaching" is next_sunday, NOT this_service. "Peter preached last week"
  is last_sunday.
- "organisation": a church or organisation named with the person ("from Cold Harbour Evangelical
  Church"), else null.
- "quote": the shortest VERBATIM extract, copied exactly from the passage, that shows the name and the
  role. It must appear word for word in that passage, and it must be a whole phrase: never stop in the
  middle of a bracket or a sentence, because the words after the name can change what it means.
- "passage": the number of the passage the quote comes from.

Do NOT list:
- Bible people (Peter, Mark, Andrew, John, Paul, Moses ...) when the passage is about them.
- Hymn writers, authors or speakers being quoted, people prayed for, missionaries being reported on,
  or anyone not themselves speaking in a service.
- Anyone preaching or speaking at ANOTHER church or event ("we pray for Andrew as he preaches in another
  church today"): that is not one of this church's services.
- Leaders of children's groups, crèche or other activities held outside the service.
- A role with no name ("our visiting preacher", "the pastor" with no name): leave it out.
- A person who is only ADDRESSED in an instruction or request. In "Sermon: Motto Text (Gareth,
  please see attached PP for possible use on screen)" Gareth is asked to put a slide up; it does not
  say he preaches. List a name only where the words say that person preaches, gives a talk or leads.
A speaker introducing themselves ("my name is Mark, I'm the pastor here") counts, with the role they are
about to take. If nobody is named, return an empty list.
TEXT;
    }

    /**
     * @return array<string, mixed>
     */
    public function responseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'speaker_name_mentions',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['mentions'],
                    'properties' => [
                        'mentions' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['name', 'role', 'service_reference', 'organisation', 'quote', 'passage'],
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'role' => ['type' => 'string', 'enum' => self::ROLES],
                                    'service_reference' => ['type' => 'string', 'enum' => self::SERVICE_REFERENCES],
                                    'organisation' => ['type' => ['string', 'null']],
                                    'quote' => ['type' => 'string'],
                                    'passage' => ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function userPrompt(SpeakerNameDocument $document): string
    {
        $lines = [
            'Document: '.($document->sourceType === 'email' ? 'order-of-service email' : 'service transcript'),
            'Service date: '.($document->date ?? 'unknown'),
            'Service: '.($document->service ?? 'unknown or more than one'),
            '',
        ];
        foreach ($document->passages as $index => $passage) {
            $lines[] = "Passage {$index} ({$passage['label']}):";
            $lines[] = $passage['text'];
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $provenance
     */
    public function validated(string $content, SpeakerNameDocument $document, array $provenance): SpeakerNameReading
    {
        $decoded = json_decode($content, true);
        if (! is_array($decoded) || array_keys($decoded) !== ['mentions'] || ! is_array($decoded['mentions']) || ! array_is_list($decoded['mentions'])) {
            return SpeakerNameReading::failed('The response did not have exactly the required fields.', $provenance);
        }
        if (count($decoded['mentions']) > self::MAX_MENTIONS) {
            return SpeakerNameReading::failed('The response listed more mentions than a service holds.', $provenance);
        }

        $mentions = [];
        $dropped = [];
        foreach ($decoded['mentions'] as $mention) {
            $reason = $this->mentionProblem($mention, $document);
            if ($reason !== null) {
                $dropped[] = ['reason' => $reason, 'mention' => is_array($mention) ? $mention : null];

                continue;
            }

            /** @var array{name: string, role: string, service_reference: string, organisation: string|null, quote: string, passage: int} $mention */
            $organisation = is_string($mention['organisation']) ? trim($mention['organisation']) : null;
            $mentions[] = [
                'name' => trim($mention['name']),
                'role' => $mention['role'],
                'service_reference' => $mention['service_reference'],
                'organisation' => $organisation === '' ? null : $organisation,
                'quote' => trim($mention['quote']),
                'passage' => $mention['passage'],
            ];
        }

        return new SpeakerNameReading(status: 'completed', mentions: $mentions, provenance: [...$provenance, 'dropped' => $dropped]);
    }

    private function mentionProblem(mixed $mention, SpeakerNameDocument $document): ?string
    {
        if (! is_array($mention)) {
            return 'not_an_object';
        }
        $name = $mention['name'] ?? null;
        $quote = $mention['quote'] ?? null;
        $passage = $mention['passage'] ?? null;
        $organisation = $mention['organisation'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return 'bad_name';
        }
        if (! in_array($mention['role'] ?? null, self::ROLES, true)) {
            return 'bad_role';
        }
        if (! in_array($mention['service_reference'] ?? null, self::SERVICE_REFERENCES, true)) {
            return 'bad_service_reference';
        }
        if ($organisation !== null && (! is_string($organisation) || mb_strlen($organisation) > 255)) {
            return 'bad_organisation';
        }
        if (! is_string($quote) || trim($quote) === '' || mb_strlen($quote) > self::MAX_QUOTE_LENGTH) {
            return 'bad_quote';
        }
        if (! is_int($passage) || ! isset($document->passages[$passage])) {
            return 'unknown_passage';
        }
        $haystack = $this->comparable($document->passages[$passage]['text']);
        if (! str_contains($haystack, $this->comparable($quote))) {
            return 'quote_not_in_passage';
        }
        if (! str_contains($this->comparable($quote), $this->comparable($name))) {
            return 'name_not_in_quote';
        }

        return null;
    }

    private function comparable(string $text): string
    {
        $text = mb_strtolower(str_replace(['’', '‘', '“', '”', '–', '—'], ["'", "'", '"', '"', '-', '-'], $text));

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
