<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\DependentSongOpening;
use App\Services\ChurchService\OutputEdges\EvidenceNeeds;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongStartGap;
use App\Services\ChurchService\SongTailSpeechOnset;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class EvidenceNeedsTest extends TestCase
{
    /** Each later kind is asked of a cut the kinds before it place, whatever order the rules asked in. */
    #[Test]
    public function the_first_stage_outstanding_is_gathered_first(): void
    {
        $needs = new EvidenceNeeds;
        self::assertNull($needs->stage());

        $needs->note(EvidenceStage::SongStems, 'stems', ['cut' => 5.0]);
        $needs->noteWindow('tail', ['start' => 1.0, 'end' => 2.0, 'window_rule' => SongTailSpeechOnset::RULE]);
        $needs->noteWindow('edge', ['start' => 3.0, 'end' => 4.0]);
        self::assertSame(EvidenceStage::Words, $needs->stage());
        self::assertSame(['edge' => ['start' => 3.0, 'end' => 4.0]], $needs->windowsAt(EvidenceStage::Words));

        $needs->note(EvidenceStage::SermonEnd, 'sermon end last', ['part' => null]);
        self::assertSame(EvidenceStage::SermonEnd, $needs->stage());
        self::assertSame(['stems' => ['cut' => 5.0]], $needs->of(EvidenceStage::SongStems));
    }

    /** A window the provider could not decode stays missing; asking again would never end. */
    #[Test]
    public function what_was_gathered_and_is_still_missing_is_not_asked_for_again(): void
    {
        $needs = new EvidenceNeeds(['refused' => true]);
        $needs->noteWindow('refused', ['start' => 1.0, 'end' => 2.0]);

        self::assertNull($needs->stage());
        self::assertSame([], $needs->windowsAt(EvidenceStage::Words));
    }

    #[Test]
    public function a_reading_for_another_plan_asks_for_nothing(): void
    {
        $needs = new EvidenceNeeds;
        $read = $needs->unasked(static function () use ($needs): string {
            $needs->unasked(static fn () => null);
            $needs->note(EvidenceStage::SongStems, 'stems', []);

            return 'read';
        });

        self::assertSame('read', $read);
        self::assertNull($needs->stage());

        $needs->note(EvidenceStage::SongStems, 'stems', []);
        self::assertSame(EvidenceStage::SongStems, $needs->stage());
    }

    #[Test]
    #[TestWith([null, EvidenceStage::Words])]
    #[TestWith(['cue-union-pause-0.8-cap-15-v3', EvidenceStage::Words])]
    #[TestWith([OutputEdgeWordTimings::LEAD_IN_RULE, EvidenceStage::Words])]
    #[TestWith([SongTailSpeechOnset::RULE, EvidenceStage::SongTail])]
    #[TestWith([DependentSongOpening::RULE, EvidenceStage::DependentOpening])]
    #[TestWith([SongStartGap::RULE, EvidenceStage::SongStart])]
    #[TestWith([SongEndSpeechOnset::RULE, EvidenceStage::SongCut])]
    public function a_window_belongs_to_the_stage_of_the_rule_that_reads_it(?string $rule, EvidenceStage $stage): void
    {
        self::assertSame($stage, EvidenceStage::ofWindow(['start' => 1.0, 'end' => 2.0, ...($rule === null ? [] : ['window_rule' => $rule])]));
    }
}
