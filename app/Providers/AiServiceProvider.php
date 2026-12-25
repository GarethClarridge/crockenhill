<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\OosSemanticAnnotator;
use App\Contracts\OosSemanticRepairer;
use App\Contracts\SermonAnalysisInterface;
use App\Contracts\ServiceStructureInterface;
use App\Contracts\ServiceTranscriptionInterface;
use App\Contracts\SpeakerNameExtractor;
use App\Contracts\TalkTypeClassifier;
use App\Contracts\TranscriptionServiceInterface;
use App\Services\ChurchService\OpenAiTalkTypeClassifier;
use App\Services\ChurchService\Structure\MockServiceStructureService;
use App\Services\ChurchService\Structure\OpenAiServiceStructureService;
use App\Services\ChurchService\Structure\ServiceStructureEvaluationTelemetry;
use App\Services\Email\OosParserEvaluationTelemetry;
use App\Services\Email\OpenAiOosSemanticAnnotator;
use App\Services\Email\OpenAiOosSemanticRepairer;
use App\Services\Media\Audio\AudioTranscriptionService;
use App\Services\Media\Audio\LocalWhisperServiceTranscriptionService;
use App\Services\Media\Audio\LocalWhisperTranscriptionService;
use App\Services\Media\Audio\MockServiceTranscriptionService;
use App\Services\Media\Audio\MockTranscriptionService;
use App\Services\Media\Audio\OpenAiServiceTranscriptionService;
use App\Services\Preacher\OpenAiSpeakerNameExtractor;
use App\Services\Sermon\MockSermonAnalysisService;
use App\Services\Sermon\SermonAnalysisEvaluationTelemetry;
use App\Services\Sermon\SermonAnalysisService;
use GuzzleHttp\Client;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use OpenAI;
use OpenAI\Contracts\ClientContract;

class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ClientContract::class, static fn (): ClientContract => self::openAiClient());
        $this->app->singleton('openai.thumbnail-review', static fn (): ClientContract => self::openAiClient(
            connectTimeout: 5,
            requestTimeout: 20,
        ));

        $this->app->alias(ClientContract::class, 'openai');
        $this->app->singleton(SermonAnalysisEvaluationTelemetry::class);
        $this->app->bind(SermonAnalysisInterface::class, function ($app): SermonAnalysisInterface {
            $serviceType = (string) config('media-processing.analysis.service', 'openai');

            // A blank setting has always meant OpenAI; only an unknown name is refused.
            return match ($serviceType) {
                'mock' => $app->make(MockSermonAnalysisService::class),
                'openai', '' => $app->make(SermonAnalysisService::class),
                default => throw new InvalidArgumentException(
                    "Unknown sermon analysis service [{$serviceType}]; expected mock or openai."
                ),
            };
        });

        $this->app->bind(TranscriptionServiceInterface::class, function ($app): TranscriptionServiceInterface {
            $serviceType = (string) config('media-processing.transcription.service', 'openai');

            // A blank setting has always meant OpenAI; only an unknown name is refused.
            return match ($serviceType) {
                'mock' => $app->make(MockTranscriptionService::class),
                'local' => $app->make(LocalWhisperTranscriptionService::class),
                'openai', '' => $app->make(AudioTranscriptionService::class),
                default => throw new InvalidArgumentException(
                    "Unknown transcription service [{$serviceType}]; expected mock, local or openai."
                ),
            };
        });

        $this->app->bind(ServiceTranscriptionInterface::class, function ($app): ServiceTranscriptionInterface {
            $serviceType = (string) config('media-processing.service_structure.transcription_service', 'mock');

            return match ($serviceType) {
                'mock' => $app->make(MockServiceTranscriptionService::class),
                'local' => $app->make(LocalWhisperServiceTranscriptionService::class),
                'openai' => $app->make(OpenAiServiceTranscriptionService::class),
                default => throw new InvalidArgumentException(
                    "Unknown service structure transcription service [{$serviceType}]; expected mock, local or openai."
                ),
            };
        });

        $this->app->singleton(ServiceStructureEvaluationTelemetry::class);
        $this->app->bind(ServiceStructureInterface::class, function ($app): ServiceStructureInterface {
            $detector = (string) config('media-processing.service_structure.detector', 'mock');

            return match ($detector) {
                'mock' => $app->make(MockServiceStructureService::class),
                'openai' => $app->make(OpenAiServiceStructureService::class),
                default => throw new InvalidArgumentException(
                    "Unknown service structure detector [{$detector}]; expected mock or openai."
                ),
            };
        });

        $this->app->bind(TalkTypeClassifier::class, OpenAiTalkTypeClassifier::class);
        $this->app->bind(SpeakerNameExtractor::class, OpenAiSpeakerNameExtractor::class);

        $this->app->singleton(OosParserEvaluationTelemetry::class);
        $this->app->bind(OosSemanticAnnotator::class, OpenAiOosSemanticAnnotator::class);
        $this->app->bind(OosSemanticRepairer::class, OpenAiOosSemanticRepairer::class);
    }

    private static function openAiClient(?int $connectTimeout = null, ?int $requestTimeout = null): ClientContract
    {
        $client = OpenAI::factory()
            ->withApiKey((string) config('openai.api_key'))
            ->withOrganization(is_string(config('openai.organization')) ? config('openai.organization') : null)
            ->withHttpClient(new Client([
                'connect_timeout' => $connectTimeout ?? (int) config('openai.connect_timeout', 10),
                'timeout' => $requestTimeout ?? (int) config('openai.request_timeout', 900),
            ]));

        if (is_string(config('openai.project'))) {
            $client->withProject(config('openai.project'));
        }

        if (is_string(config('openai.base_uri'))) {
            $client->withBaseUri(config('openai.base_uri'));
        }

        return $client->make();
    }
}
