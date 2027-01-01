<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Services\ChurchService\Structure\ServicePlanClaims;
use App\Services\ChurchService\Structure\ServiceStructureDrawExecutor;
use App\Services\ChurchService\Structure\ValidationContext;
use App\Services\ChurchService\Structure\ValidationResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

class ServicePlanClaimsTest extends TestCase
{
    #[Test]
    public function duplicate_generic_prayer_links_are_withdrawn_without_losing_either_prayer(): void
    {
        $result = $this->draw(ServiceSectionType::Prayer, ['Prayer'], [1, 1]);
        $this->assertNotContains('duplicate_oos_item', $result['validation']->failureCodes());
        $this->assertSame([null, null, null], array_column($result['refined']->sections, 'oosItemId'));
        $this->assertCount(2, $result['refined']->sectionsOfType(ServiceSectionType::Prayer));

        $named = $this->draw(ServiceSectionType::Prayer, ['Prayer of remembrance'], [1, 1]);
        $this->assertContains('duplicate_oos_item', $named['validation']->failureCodes());
        $single = $this->draw(ServiceSectionType::Prayer, ['Prayer'], [1, null]);
        $this->assertSame(1, $single['refined']->sections[0]->oosItemId);
    }

    #[Test]
    public function equivalent_adjacent_readings_share_the_first_link_but_a_missing_verse_remains_disputed(): void
    {
        $items = ['Colossians 2:20-23, 3:1-17', 'Colossians 2:20-3:17'];
        $result = $this->draw(ServiceSectionType::BibleReading, $items, [2], $items[1]);
        $this->assertSame(1, $result['refined']->sections[0]->oosItemId);
        $this->assertSame($items[1], $result['refined']->sections[0]->readingReference);
        $both = $this->draw(ServiceSectionType::BibleReading, $items, [1, 2], $items[1]);
        $this->assertSame(2, $both['refined']->sections[1]->oosItemId);
        $gap = $this->draw(ServiceSectionType::BibleReading, ['Luke 23:1-16, 18-25', 'Luke 23:1-25'], [2], 'Luke 23:1-25');
        $this->assertSame(2, $gap['refined']->sections[0]->oosItemId);
    }

    /**
     * @param  list<string>  $titles
     * @param  list<int|null>  $links
     * @return array{refined: ServiceStructure, validation: ValidationResult}
     */
    private function draw(ServiceSectionType $type, array $titles, array $links, ?string $reference = null): array
    {
        $items = $types = $sections = [];
        foreach ($titles as $i => $title) {
            $types[$i + 1] = $type;
            $items[] = ['id' => $i + 1, 'position' => $i + 1, 'title' => $title, 'type' => $type->value];
        }
        foreach ($links as $i => $id) {
            $sections[] = new ServiceStructureSection($type, 'Section', $i * 200, ($i + 1) * 200, 0.95, $id, null, $reference);
        }
        $sections[] = new ServiceStructureSection(ServiceSectionType::Sermon, 'Sermon', 400, 2400, 0.95, null, null, null);
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 2400.0, 'text' => 'Let us pray.'],
        ], 2400, ChurchServiceTranscript::SOURCE_MOCK);

        return app(ServiceStructureDrawExecutor::class)->refineAndValidate([
            'transcript' => $transcript->toArray(),
            'audio_timeline' => AudioTimelineFixture::payload([], 2400),
            'oos_items' => $items,
            'validation_context' => ServiceStructureDrawExecutor::contextSnapshot(new ValidationContext(2400, 2300, $types)),
        ], ServiceStructure::fromSections($sections));
    }

    #[Test]
    public function an_update_and_its_prayer_do_not_compete_for_a_prayer_focus_item(): void
    {
        $context = new ValidationContext(800, 700, [1 => ServiceSectionType::Prayer, 2 => ServiceSectionType::Prayer]);
        $update = new ServiceStructureSection(ServiceSectionType::ShortTalk, 'Local Mission Trust update', 0, 200, 0.95, 1, null, null, talkType: TalkType::PartnerUpdate);
        foreach ([null, 2] as $link) {
            $prayer = new ServiceStructureSection(ServiceSectionType::Prayer, 'Prayer for mission', 200, 300, 0.95, $link, null, null);
            $structure = ServiceStructure::fromSections([$update, $prayer]);
            $claims = app(ServicePlanClaims::class);
            foreach (['Prayer for the nation', 'Other prayer focus', 'XYZ prayer focus.pptx'] as $title) {
                self::assertSame($structure, $claims->resolve($structure, $context, [['id' => 1, 'title' => $title]]));
            }
            $result = $claims->resolve($structure, $context, [['id' => 1, 'title' => 'LMT prayer focus.pptx'], ['id' => 2, 'title' => 'Prayer - LMT focus']]);
            self::assertSame([null, $link ?? 1], array_column($result->sections, 'oosItemId'));
        }
    }
}
