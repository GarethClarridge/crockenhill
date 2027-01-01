<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/** The roles on the Sunday rota that can be marked as needing cover. */
enum RotaRole: string
{
    use HasValues;

    // In the rough order of the service, which is the order they are shown in.
    case Leader = 'leader';
    case ChildrensTalk = 'childrens_talk';
    case Mission = 'mission';
    case Reader = 'reader';
    case Preacher = 'preacher';
    case CommunionLeader = 'communion_leader';
    case CommunionPrayer = 'communion_prayer';
    case CommunionDistribution = 'communion_distribution';

    /** @return list<self> The roles every service must have somebody for */
    public static function required(): array
    {
        return [self::Leader, self::Preacher];
    }

    /** @return list<self> The roles at communion, in the order they are listed */
    public static function communion(): array
    {
        return [self::CommunionLeader, self::CommunionPrayer, self::CommunionDistribution];
    }

    /**
     * Who can be needed at a service. Only mornings have a children's talk and a mission slot.
     *
     * @return list<self>
     */
    public static function at(SermonService $service, bool $communion): array
    {
        return array_values(array_filter(self::cases(), static fn (self $role): bool => match (true) {
            in_array($role, [self::ChildrensTalk, self::Mission], true) => $service === SermonService::Morning,
            in_array($role, self::communion(), true) => $communion,
            default => true,
        }));
    }

    public function label(): string
    {
        return match ($this) {
            self::Leader => 'Leader',
            self::Preacher => 'Preacher',
            self::Reader => 'Bible reader',
            self::ChildrensTalk => 'Children’s talk',
            self::Mission => 'Mission slot',
            self::CommunionLeader => 'Leading communion',
            self::CommunionPrayer => 'Praying at communion',
            self::CommunionDistribution => 'Distributing communion',
        };
    }
}
