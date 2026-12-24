<?php

declare(strict_types=1);

namespace App\Enums;

use Illuminate\Support\Facades\Config;

/**
 * How well the congregation is likely to know a song, judged only from its recorded uses. The
 * record is incomplete, so the lowest tier says that no use is recorded, not that the song is new.
 */
enum SongFamiliarity: string
{
    case Familiar = 'familiar';
    case Occasional = 'occasional';
    case NoRecordedUse = 'no_recorded_use';

    /**
     * @param  int  $recentUses  Distinct occurrences within `familiar_within_years`.
     * @param  int  $knownUses  Distinct occurrences within `known_within_years`.
     */
    public static function fromCounts(int $recentUses, int $knownUses): self
    {
        return match (true) {
            $recentUses >= self::familiarMinOccurrences() => self::Familiar,
            $knownUses > 0 => self::Occasional,
            default => self::NoRecordedUse,
        };
    }

    public static function familiarMinOccurrences(): int
    {
        return Config::integer('service-tracking.familiarity.familiar_min_occurrences');
    }

    public static function familiarWithinYears(): int
    {
        return Config::integer('service-tracking.familiarity.familiar_within_years');
    }

    public static function knownWithinYears(): int
    {
        return Config::integer('service-tracking.familiarity.known_within_years');
    }

    public function label(): string
    {
        return match ($this) {
            self::Familiar => 'Familiar',
            self::Occasional => 'Occasional',
            self::NoRecordedUse => 'No recorded use',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Familiar => 'success',
            self::Occasional => 'amber',
            self::NoRecordedUse => 'default',
        };
    }

    public function description(): string
    {
        $minimum = self::familiarMinOccurrences();
        $recent = self::familiarWithinYears();
        $known = self::knownWithinYears();

        return match ($this) {
            self::Familiar => "At least {$minimum} recorded uses in the last {$recent} years.",
            self::Occasional => "At least one recorded use in the last {$known} years, but fewer than {$minimum} in the last {$recent}.",
            self::NoRecordedUse => "No recorded use in the last {$known} years. Our records may be incomplete.",
        };
    }
}
