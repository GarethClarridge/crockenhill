<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;

final class PlayedRecordingPartners
{
    public static function key(ServiceSection $section): string
    {
        return implode('|', [
            $section->processingLog->processing_id,
            $section->section_order,
            (float) $section->start_time,
            (float) $section->end_time,
        ]);
    }

    /** @param list<int> $ids
     * @return array<string, ServiceSection>
     */
    public static function byLocalIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ServiceSection::query()->with('processingLog')
            ->where('section_type', ServiceSectionType::Song)
            ->whereKey($ids)->get()->keyBy(self::key(...))->all();
    }

    /** @param list<string> $keys
     * @return list<string>
     */
    public static function runKeys(array $keys): array
    {
        return array_values(array_unique(array_map(static fn (string $key): string => explode('|', $key, 2)[0], $keys)));
    }

    /** @param list<string> $keys
     * @return array<string, ServiceSection>
     */
    public static function resolve(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return ServiceSection::query()->with('processingLog')
            ->where('section_type', ServiceSectionType::Song)
            ->whereHas('processingLog', fn ($query) => $query->whereIn('processing_id', self::runKeys($keys))
                ->whereNull('superseded_at')->whereNull('superseded_by_processing_log_id'))
            ->get()->toBase()->keyBy(self::key(...))->only($keys)->all();
    }
}
