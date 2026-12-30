<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/** The roles on the Sunday rota that can be marked as needing cover. */
enum RotaRole: string
{
    use HasValues;

    case Leader = 'leader';
    case Preacher = 'preacher';
    case Reader = 'reader';
    case ChildrensTalk = 'childrens_talk';

    public function label(): string
    {
        return match ($this) {
            self::Leader => 'Leader',
            self::Preacher => 'Preacher',
            self::Reader => 'Bible reader',
            self::ChildrensTalk => 'Children’s talk',
        };
    }
}
