<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Contracts\OosSemanticAnnotator;
use App\Contracts\OosSemanticRepairer;
use App\Contracts\SermonAnalysisInterface;
use App\Contracts\ServiceStructureInterface;
use App\Contracts\ServiceTranscriptionInterface;
use App\Contracts\TranscriptionServiceInterface;
use App\Services\ChurchService\Structure\MockServiceStructureService;
use App\Services\ChurchService\Structure\OpenAiServiceStructureService;
use App\Services\Email\OpenAiOosSemanticAnnotator;
use App\Services\Email\OpenAiOosSemanticRepairer;
use App\Services\Media\Audio\AudioTranscriptionService;
use App\Services\Media\Audio\LocalWhisperServiceTranscriptionService;
use App\Services\Media\Audio\LocalWhisperTranscriptionService;
use App\Services\Media\Audio\MockServiceTranscriptionService;
use App\Services\Media\Audio\MockTranscriptionService;
use App\Services\Media\Audio\OpenAiServiceTranscriptionService;
use App\Services\Sermon\MockSermonAnalysisService;
use App\Services\Sermon\SermonAnalysisService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AiServiceProviderTest extends TestCase
{
    #[Test]
    public function sermon_analysis_interface_resolves_to_mock_when_configured(): void
    {
        config()->set('media-processing.analysis.service', 'mock');
        $this->app->forgetInstance(SermonAnalysisInterface::class);

        $this->assertInstanceOf(MockSermonAnalysisService::class, $this->app->make(SermonAnalysisInterface::class));
    }

    #[Test]
    public function transcription_service_interface_resolves_to_mock_when_configured(): void
    {
        config()->set('media-processing.transcription.service', 'mock');
        $this->app->forgetInstance(TranscriptionServiceInterface::class);

        $this->assertInstanceOf(MockTranscriptionService::class, $this->app->make(TranscriptionServiceInterface::class));
    }

    /** @param class-string $implementation */
    #[Test]
    #[DataProvider('paidAndLocalServices')]
    public function sermon_services_resolve_each_accepted_setting(
        string $configKey,
        ?string $value,
        string $contract,
        string $implementation,
    ): void {
        config()->set('media-processing.analysis.openai_api_key', 'test-key');
        config()->set($configKey, $value);

        $this->assertInstanceOf($implementation, $this->app->make($contract));
    }

    /** @return iterable<string, array{string, string|null, class-string, class-string}> */
    public static function paidAndLocalServices(): iterable
    {
        $analysis = 'media-processing.analysis.service';
        $transcription = 'media-processing.transcription.service';

        yield 'analysis openai' => [$analysis, 'openai', SermonAnalysisInterface::class, SermonAnalysisService::class];
        yield 'analysis blank' => [$analysis, '', SermonAnalysisInterface::class, SermonAnalysisService::class];
        yield 'analysis null' => [$analysis, null, SermonAnalysisInterface::class, SermonAnalysisService::class];
        yield 'transcription openai' => [$transcription, 'openai', TranscriptionServiceInterface::class, AudioTranscriptionService::class];
        yield 'transcription local' => [$transcription, 'local', TranscriptionServiceInterface::class, LocalWhisperTranscriptionService::class];
        yield 'transcription blank' => [$transcription, '', TranscriptionServiceInterface::class, AudioTranscriptionService::class];
        yield 'transcription null' => [$transcription, null, TranscriptionServiceInterface::class, AudioTranscriptionService::class];
    }

    #[Test]
    public function sermon_analysis_interface_throws_on_an_unknown_service(): void
    {
        config()->set('media-processing.analysis.service', 'mok');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown sermon analysis service [mok]; expected mock or openai.');

        $this->app->make(SermonAnalysisInterface::class);
    }

    #[Test]
    public function transcription_service_interface_throws_on_an_unknown_service(): void
    {
        config()->set('media-processing.transcription.service', 'locl');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown transcription service [locl]; expected mock, local or openai.');

        $this->app->make(TranscriptionServiceInterface::class);
    }

    #[Test]
    public function semantic_oos_contracts_resolve_to_openai_implementations(): void
    {
        $this->assertInstanceOf(OpenAiOosSemanticAnnotator::class, $this->app->make(OosSemanticAnnotator::class));
        $this->assertInstanceOf(OpenAiOosSemanticRepairer::class, $this->app->make(OosSemanticRepairer::class));
    }

    #[Test]
    public function service_transcription_interface_defaults_to_mock(): void
    {
        $this->assertInstanceOf(
            MockServiceTranscriptionService::class,
            $this->app->make(ServiceTranscriptionInterface::class)
        );
    }

    #[Test]
    public function service_transcription_interface_resolves_openai_and_local_implementations(): void
    {
        config()->set('media-processing.service_structure.transcription_service', 'openai');
        $this->assertInstanceOf(
            OpenAiServiceTranscriptionService::class,
            $this->app->make(ServiceTranscriptionInterface::class)
        );

        config()->set('media-processing.service_structure.transcription_service', 'local');
        $this->assertInstanceOf(
            LocalWhisperServiceTranscriptionService::class,
            $this->app->make(ServiceTranscriptionInterface::class)
        );
    }

    #[Test]
    public function service_transcription_interface_throws_on_an_unknown_service(): void
    {
        config()->set('media-processing.service_structure.transcription_service', 'carrier-pigeon');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('carrier-pigeon');

        $this->app->make(ServiceTranscriptionInterface::class);
    }

    #[Test]
    public function service_structure_interface_defaults_to_mock(): void
    {
        $this->assertInstanceOf(
            MockServiceStructureService::class,
            $this->app->make(ServiceStructureInterface::class)
        );
    }

    #[Test]
    public function service_structure_interface_resolves_the_openai_detector(): void
    {
        config()->set('media-processing.service_structure.detector', 'openai');

        $this->assertInstanceOf(
            OpenAiServiceStructureService::class,
            $this->app->make(ServiceStructureInterface::class)
        );
    }

    #[Test]
    public function service_structure_interface_throws_on_an_unknown_detector(): void
    {
        config()->set('media-processing.service_structure.detector', 'crystal-ball');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('crystal-ball');

        $this->app->make(ServiceStructureInterface::class);
    }
}
