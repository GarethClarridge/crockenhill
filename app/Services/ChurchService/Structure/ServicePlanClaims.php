<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Services\Scripture\ScriptureReferenceResolver;

/** Resolve ambiguous links within one draw, leaving its raw claims and the plan intact. */
final readonly class ServicePlanClaims
{
    public function __construct(private ScriptureReferenceResolver $references) {}

    public function resolve(ServiceStructure $structure, ValidationContext $context, mixed $items): ServiceStructure
    {
        if (! is_array($items)) {
            return $structure;
        }

        $titles = [];
        foreach ($items as $entry) {
            if (is_array($entry) && is_int($entry['id'] ?? null) && is_string($entry['title'] ?? null)) {
                $titles[$entry['id']] = $entry['title'];
            }
        }
        $claims = [];
        foreach ($structure->sections as $index => $section) {
            if ($section->oosItemId !== null) {
                $claims[$section->oosItemId][] = $index;
            }
        }

        $sections = $structure->sections;
        $readings = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! is_int($item['id'] ?? null) || ! is_string($item['title'] ?? null)) {
                continue;
            }

            $id = $item['id'];
            $type = $context->oosItemTypes[$id] ?? null;
            if ($type === ServiceSectionType::BibleReading && is_int($item['position'] ?? null)) {
                $readings[] = $item;
            }

            $indexes = $claims[$id] ?? [];
            if ($type === ServiceSectionType::Prayer && count($indexes) === 1) {
                $i = $indexes[0];
                $update = $sections[$i];
                $prayer = $sections[$i + 1] ?? null;
                if ($update->type === ServiceSectionType::ShortTalk && $update->talkType === TalkType::PartnerUpdate
                    && $prayer?->type === ServiceSectionType::Prayer && $this->matchesFocus($update, $item['title'])) {
                    // Keep an existing prayer link only when both plan entries name the same partner.
                    $link = $prayer->oosItemId;
                    if ($link === null) {
                        $sections[$i] = $this->relink($update, null);
                        $sections[$i + 1] = $this->relink($prayer, $id);
                    } elseif (($context->oosItemTypes[$link] ?? null) === ServiceSectionType::Prayer && is_string($titles[$link] ?? null) && $this->matchesFocus($update, $titles[$link])) {
                        $sections[$i] = $this->relink($update, null);
                    }
                }
            }
            if ($type === ServiceSectionType::Prayer && count($indexes) > 1
                && in_array(strtolower(trim($item['title'])), ['prayer', 'prayers'], true)
                && array_all($indexes, static fn (int $i): bool => $sections[$i]->type === ServiceSectionType::Prayer)) {
                foreach ($indexes as $i) {
                    $sections[$i] = $this->relink($sections[$i], null);
                }
            }
        }

        // Only one recorded reading against two consecutive plan entries. Use the first
        // entry when both cover every verse. A shared start and end can conceal a gap.
        if (count($readings) === 2 && count($structure->sectionsOfType(ServiceSectionType::BibleReading)) === 1) {
            [$first, $second] = $readings;
            $indexes = $claims[$second['id']] ?? [];
            if ($second['position'] === $first['position'] + 1 && ! isset($claims[$first['id']]) && count($indexes) === 1) {
                $i = $indexes[0];
                $section = $sections[$i];
                if ($section->type === ServiceSectionType::BibleReading && $section->readingReference !== null
                    && $this->references->sameContinuousReading($section->readingReference, $first['title'])
                    && $this->references->sameContinuousReading($section->readingReference, $second['title'])) {
                    $sections[$i] = $this->relink($section, $first['id']);
                }
            }
        }

        return $sections === $structure->sections ? $structure : new ServiceStructure(
            array_values($sections), $structure->notes, $structure->model, $structure->summary,
            $structure->notices, $structure->chapterMarkers, $structure->sermonAbsence,
        );
    }

    private function matchesFocus(ServiceStructureSection $update, string $title): bool
    {
        if (! preg_match('/\bprayer\b/i', $title) || ! preg_match('/\bfocus\b/i', $title)) {
            return false;
        }
        preg_match_all('/\b[A-Z][a-z]+\b/', $update->title ?? '', $words);
        $initials = implode('', array_map(static fn (string $word): string => $word[0], array_diff($words[0], ['Update', 'Partner', 'The'])));

        return strlen($initials) >= 3 && preg_match('/\b'.$initials.'\b/', $title) === 1;
    }

    private function relink(ServiceStructureSection $section, ?int $id): ServiceStructureSection
    {
        return ServiceStructureSection::fromArray([...$section->toArray(), 'oos_item_id' => $id]) ?? $section;
    }
}
