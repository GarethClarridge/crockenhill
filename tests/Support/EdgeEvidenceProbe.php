<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EvidenceNeeds;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\AgreedSpeech;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\Media\Audio\AudioTimeline;

/** Observe the input to AgreedSpeech before a split can replace it (#1524). */
final class EdgeEvidenceProbe extends AgreedSpeech
{
    /** @var list<float> */
    public array $cuts = [];

    public function before(OutputEdgeEvidence $evidence, ?array $decision, ?AudioTimeline $timeline, ?string $lyrics, array $cues, ?array &$stems = null): ?array
    {
        if (EdgeReason::of($decision)?->fadesIntoSpeech() && isset($decision['last_sound']) && $timeline !== null) {
            $this->cuts[] = (float) $decision['time'];
        }

        return parent::before($evidence, $decision, $timeline, $lyrics, $cues, $stems);
    }

    /**
     * Read the bank separately, so the probes cannot supply evidence to the planner.
     *
     * @param  array<string,mixed>  $plan
     * @return list<array<string,mixed>>
     */
    public function coverage(MediaProcessingLog $log, array $plan): array
    {
        $results = [];
        foreach (array_unique($this->cuts) as $cut) {
            $needs = new EvidenceNeeds;
            $probe = new OutputEdgeEvidence($log, needs: $needs);
            $windows = app(SongEndSpeechOnset::class)->windows($cut, $probe->duration);
            $probe->ask($windows);
            $results[] = [
                'issue' => 1524, 'input' => $cut, 'windows' => count($windows),
                'missing' => array_values($needs->windowsAt(EvidenceStage::SongCut)),
                'stems_available' => $probe->stems($cut) !== null,
            ];
        }
        foreach ($plan['cue_edge_widening'] ?? [] as $edge) {
            if ($edge['edge'] !== 'start' || ! isset($edge['dead_feed']['time'])) {
                continue;
            }
            $cut = (float) $edge['dead_feed']['time'];
            $needs = new EvidenceNeeds;
            $probe = new OutputEdgeEvidence($log, needs: $needs);
            $cues = $probe->cues();
            $windows = array_filter([$probe->timingWindow($cues, $cut), $probe->wideWindow($cues, $cut)]);
            $probe->ask($windows);
            $results[] = [
                'issue' => 1523, 'input' => $cut, 'windows' => count($windows),
                'missing' => array_values($needs->windowsAt(EvidenceStage::Words)),
            ];
        }

        return $results;
    }
}
