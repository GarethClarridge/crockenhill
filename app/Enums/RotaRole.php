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
     * Who can be needed at a service. Only mornings have a children's talk and a mission slot, and each
     * can be switched off.
     *
     * @return list<self>
     */
    public static function at(SermonService $service, bool $communion, bool $childrensTalk, bool $missionSlot): array
    {
        return array_values(array_filter(self::cases(), static fn (self $role): bool => match (true) {
            $role === self::ChildrensTalk => $childrensTalk && $service === SermonService::Morning,
            $role === self::Mission => $missionSlot && $service === SermonService::Morning,
            in_array($role, self::communion(), true) => $communion,
            default => true,
        }));
    }

    /**
     * The role whose person also does this one when nobody is named for it. Nothing is assumed about who
     * leads communion, and mornings have their own names for distributing it.
     */
    public function usuallyDoneBy(SermonService $service): ?self
    {
        return match ($this) {
            self::Reader => self::Leader,
            self::CommunionPrayer => self::CommunionLeader,
            self::CommunionDistribution => $service === SermonService::Evening ? self::CommunionLeader : null,
            default => null,
        };
    }

    /** What somebody in a role that others follow is doing, to say why they have another role too. */
    public function doing(): string
    {
        return match ($this) {
            self::Leader => 'leading the service',
            default => lcfirst($this->label()),
        };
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
