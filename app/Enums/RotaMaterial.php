<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/** What a service is about that can be planned as a series: its children's talk, or its sermon. */
enum RotaMaterial: string
{
    use HasValues;

    case ChildrensTalk = 'childrens_talk';
    case Sermon = 'sermon';

    public function label(): string
    {
        return match ($this) {
            self::ChildrensTalk => 'Children’s talks',
            self::Sermon => 'Sermons',
        };
    }

    /** Whoever gives it. They keep their own dates when the material is planned. */
    public function role(): RotaRole
    {
        return match ($this) {
            self::ChildrensTalk => RotaRole::ChildrensTalk,
            self::Sermon => RotaRole::Preacher,
        };
    }

    /** @return non-empty-list<SermonService> The services that have it */
    public function services(): array
    {
        return match ($this) {
            self::ChildrensTalk => [SermonService::Morning],
            self::Sermon => [SermonService::Morning, SermonService::Evening],
        };
    }

    /**
     * The words as a service plan stores them. A children's talk has no passage.
     *
     * @return array<string, string|null>
     */
    public function planAttributes(?string $series, ?string $title, ?string $passage): array
    {
        return match ($this) {
            self::ChildrensTalk => ['childrens_talk_series' => $series, 'childrens_talk_subject' => $title],
            self::Sermon => ['sermon_series' => $series, 'sermon_title' => $title, 'passage' => $passage],
        };
    }

    /** @return array{string, string} Where a service plan stores who gives it: the preacher's ID, then their name */
    public function speakerColumns(): array
    {
        return match ($this) {
            self::ChildrensTalk => ['childrens_talk_preacher_id', 'childrens_talk_speaker'],
            self::Sermon => ['preacher_id', 'preacher_name'],
        };
    }

    /** One of them, in a sentence. */
    public function one(): string
    {
        return match ($this) {
            self::ChildrensTalk => 'talk',
            self::Sermon => 'sermon',
        };
    }
}
