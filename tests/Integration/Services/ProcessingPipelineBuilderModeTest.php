<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Jobs\DetectServiceStructure;
use App\Jobs\MarkPlayedRecordings;
use App\Jobs\ProjectLivestreamServiceStructure;
use App\Jobs\ProposeSectionTalkTypes;
use App\Jobs\TranscribeFullService;
use App\Jobs\TranscribeOutputEdges;
use App\Models\MediaProcessingLog;
use App\Services\Processing\ProcessingPipelineBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProcessingPipelineBuilderModeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function structure_is_detected_in_first_chains_and_not_after_a_review(): void
    {
        $builder = new ProcessingPipelineBuilder;
        $livestream = MediaProcessingLog::factory()->livestream()->pending()->create();
        $autoTrim = MediaProcessingLog::factory()->video()->pending()->create([
            'processing_metadata' => ['video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM],
        ]);

        foreach ([$builder->buildLivestreamChainJobs($livestream), $builder->buildAutoTrimVideoPipeline($autoTrim)] as $jobs) {
            $classes = array_map(get_class(...), $jobs);
            $this->assertContains(TranscribeFullService::class, $classes);
            $this->assertContains(DetectServiceStructure::class, $classes);
        }

        $this->assertNotContains(DetectServiceStructure::class, array_map(get_class(...), $builder->buildLivestreamPostReviewChainJobs($livestream)));
    }

    #[Test]
    public function proposal_placement_follows_settled_structure_in_every_chain_and_resume_path(): void
    {
        $builder = new ProcessingPipelineBuilder;
        $log = MediaProcessingLog::factory()->livestream()->make();

        foreach ([$builder->buildLivestreamChainJobs($log), $builder->buildLivestreamDetectionOnlyChainJobs($log), $builder->buildAutoTrimVideoPipeline($log), $builder->buildLivestreamPostReviewChainJobs($log), $builder->buildAutoTrimVideoPostReviewChainJobs($log)] as $jobs) {
            $classes = array_map(get_class(...), $jobs);
            $index = array_search(ProposeSectionTalkTypes::class, $classes, true);
            $this->assertIsInt($index);
            $this->assertSame(1, count(array_filter($classes, fn (string $class): bool => $class === ProposeSectionTalkTypes::class)));
            if ($index > 0) {
                // The played-recording mark (S18) sits between the refining projection and the proposals.
                $previous = $classes[$index - 1] === MarkPlayedRecordings::class ? $classes[$index - 2] : $classes[$index - 1];
                $this->assertContains($previous, [ProjectLivestreamServiceStructure::class, DetectServiceStructure::class]);
            }
            if (in_array(TranscribeOutputEdges::class, $classes, true)) {
                $this->assertSame(TranscribeOutputEdges::class, $classes[$index + 1]);
            }
        }
        foreach ([$builder->buildAudioPipeline($log), $builder->buildDirectVideoPipeline($log), $builder->buildServiceWithoutOwnSermonChainJobs($log), $builder->buildLivestreamTranscriptionOnlyChainJobs($log)] as $jobs) {
            $this->assertNotContains(ProposeSectionTalkTypes::class, array_map(get_class(...), $jobs));
        }
    }
}
