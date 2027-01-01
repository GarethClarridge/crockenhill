<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Data\OrderOfServiceEmail;
use App\Data\PlannedServiceItem;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\Song;
use App\Support\SermonContentFormatter;
use Illuminate\Support\Collection;

/**
 * Writes the order-of-service email from a service's plan (#1587).
 *
 * It is made afresh each time, so whatever the rota says now is what it says. Nobody who needs cover
 * is named, as {@see RotaServicePlan::settledPerson()} decides. Anything not known yet is said to be.
 */
class OrderOfServiceEmailPresenter
{
    private const string UNKNOWN = 'to be confirmed';

    /** Null while there is nothing to send: no order is saved, or the service is not held here. */
    public function email(RotaServiceOrder $order): ?OrderOfServiceEmail
    {
        $plan = $order->plan;

        if (! $order->isSaved() || $plan->not_held_here) {
            return null;
        }

        $date = $plan->sunday->date->format('l j F Y');
        $songs = $order->songs();
        $people = [
            'Leader: '.($plan->settledPerson(RotaRole::Leader) ?? self::UNKNOWN),
            'Preacher: '.($plan->settledPerson(RotaRole::Preacher) ?? self::UNKNOWN),
        ];

        if ($plan->prayer_topics !== null) {
            $people[] = "Prayer topics: {$plan->prayer_topics}";
        }

        $lines = [];

        foreach ($order->items ?? [] as $item) {
            if (! $item->isOn($plan)) {
                continue;
            }

            $lines[] = $this->line($item, $plan, $songs);

            if ($item->type === ServiceSectionType::Sermon) {
                $points = SermonContentFormatter::plainTextOutline($order->sermon_points);
                $lines = [...$lines, ...($points === null ? [] : array_map(static fn (string $line): string => "   {$line}", explode("\n", $points)))];
            }
        }

        return new OrderOfServiceEmail(
            "Order of service: {$date}, {$plan->service->value}",
            implode("\n\n", ["{$plan->service->label()} service, {$date}", implode("\n", $people), implode("\n", $lines)]),
        );
    }

    /**
     * One item as the email says it.
     *
     * @param  Collection<int, Song>  $songs  The chosen songs, by id
     */
    public function line(PlannedServiceItem $item, RotaServicePlan $plan, Collection $songs): string
    {
        $words = $item->role === null ? $this->ownWords($item, $songs) : $this->rotaWords($item->role, $plan);

        return $item->role === null && $item->type === ServiceSectionType::Other
            ? (string) $words
            : implode(': ', array_filter([$item->label(), $words]));
    }

    /** What the rota says about its part of the service. */
    public function rotaWords(RotaRole $role, RotaServicePlan $plan): ?string
    {
        $person = $plan->settledPerson($role) ?? ($plan->needsCover($role) ? self::UNKNOWN : null);

        return match ($role) {
            RotaRole::Reader => ($plan->passage ?? self::UNKNOWN).($person === null ? '' : ", read by {$person}"),
            RotaRole::Preacher => implode(', ', array_filter([$plan->subject($role), $plan->passage])) ?: null,
            RotaRole::CommunionLeader => $this->communion($plan),
            default => implode(', ', array_filter([$plan->subject($role), $person])) ?: self::UNKNOWN,
        };
    }

    /** @param  Collection<int, Song>  $songs */
    private function ownWords(PlannedServiceItem $item, Collection $songs): ?string
    {
        return $item->isSongToChoose() ? 'to be chosen' : $songs->get($item->songId ?? 0)?->nameWithPraiseNumber() ?? $item->title;
    }

    /** Whoever leads it also prays, and in the evening distributes it, so only anybody else is named for those. */
    private function communion(RotaServicePlan $plan): ?string
    {
        $people = [];

        foreach (RotaRole::communion() as $role) {
            $person = $plan->needsCover($role) ? self::UNKNOWN : ($plan->duty($role)->isInherited() ? null : $plan->settledPerson($role));

            if ($person !== null) {
                $people[] = match ($role) {
                    RotaRole::CommunionPrayer => "prayer: {$person}",
                    RotaRole::CommunionDistribution => "distributed by {$person}",
                    default => "led by {$person}",
                };
            }
        }

        return implode('; ', $people) ?: null;
    }
}
