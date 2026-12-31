<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMoveCause;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Services\Scripture\ScriptureReferenceResolver;

/**
 * What a sermon's new passage does to those beside it in its series (#1605): verses now missed, verses
 * now in two sermons, and sermons it now covers.
 *
 * Only a gap or overlap that this change makes is reported, so one that was already planned is taken as
 * meant. Anything but unbroken passages of one book, in order, is left to the planner without a word.
 */
final readonly class RotaPassageCheck
{
    /**
     * @param  non-empty-list<string>  $notices  In words, with the exact verses
     * @param  string  $passage  The new one
     * @param  list<RotaSeriesItem>  $covered  Those it now holds all of
     * @param  RotaSeriesItem|null  $next  The first one after it that it doesn't cover, when that could start elsewhere
     * @param  string|null  $nextPassage  What that one could have instead, ending where it does now
     */
    private function __construct(public array $notices, public string $passage, public array $covered = [], public ?RotaSeriesItem $next = null, public ?string $nextPassage = null) {}

    /**
     * @param  RotaSeries  $series  With its items and their services
     * @param  RotaSeriesItem  $item  The one whose passage is changed
     * @return self|null Null when there is nothing to say
     */
    public static function of(RotaSeries $series, RotaSeriesItem $item, ?string $before, ?string $after, RotaMoveServices $services): ?self
    {
        $was = self::range($before);
        $is = self::range($after);

        if ($was === null || $is === null || ! $was->isInBookOf($is) || $was->equals($is)) {
            return null;
        }

        $notices = $covered = [];
        $next = $nextPassage = null;
        $previous = $series->items->last(static fn (RotaSeriesItem $one): bool => $one->position < $item->position);
        $range = self::range($previous?->words()['passage']);

        if ($previous !== null && $range !== null && self::isInOrder($range, $was, $is)) {
            $missed = $was->first <= $range->last + 1 ? VerseRange::between($is->book, $range->last + 1, $is->first - 1) : null;
            $repeated = $was->first > $range->last ? VerseRange::between($is->book, $is->first, min($range->last, $is->last)) : null;

            if ($missed !== null) {
                $notices[] = "{$missed} would be missed, between “{$previous->label()}” and this sermon.";
            } elseif ($repeated !== null) {
                $notices[] = "{$repeated} would be in both “{$previous->label()}” and this sermon.";
            }
        }

        // One that ends inside the sermon before it says nothing certain about where the next should start.
        $following = $range !== null && $range->isInBookOf($is) && $range->first <= $is->first && $range->last >= $is->last
            ? []
            : $series->items->filter(static fn (RotaSeriesItem $one): bool => $one->position > $item->position);
        $reached = [$was, $is];

        foreach ($following as $one) {
            $range = self::range($one->words()['passage']);

            if ($range === null || array_any($reached, static fn (VerseRange $earlier): bool => ! self::isInOrder($earlier, $range))) {
                break;
            }

            if ($is->covers($range)) {
                $reached[] = $range;

                if (! $was->covers($range)) {
                    $covered[] = $one;
                    $notices[] = "This sermon would now cover all of “{$one->label()}”.";
                }

                continue;
            }

            $missed = $was->last >= $range->first - 1 ? VerseRange::between($is->book, $is->last + 1, $range->first - 1) : null;
            $repeated = $was->last < $range->first ? VerseRange::between($is->book, $range->first, $is->last) : null;

            if ($missed !== null || $repeated !== null) {
                $notices[] = $missed !== null
                    ? "{$missed} would be missed, between this sermon and “{$one->label()}”."
                    : "{$repeated} would be in both this sermon and “{$one->label()}”.";
                $next = $one;
                $nextPassage = (string) VerseRange::between($is->book, $is->last + 1, $range->last);
            }

            break;
        }

        if ($notices === []) {
            return null;
        }

        // One that is recorded, or whose service has no sermon now, stays as it is: there is only something to say.
        return array_all(array_filter([...$covered, $next]), static fn (RotaSeriesItem $one): bool => self::canChange($one, $services))
            ? new self($notices, (string) $is, $covered, $next, $nextPassage)
            : new self($notices, (string) $is);
    }

    public function cause(): RotaMoveCause
    {
        return match (true) {
            $this->covered !== [] => RotaMoveCause::PassageCovers,
            $this->next !== null => RotaMoveCause::PassageMeets,
            default => RotaMoveCause::PassageNoted,
        };
    }

    private static function range(?string $passage): ?VerseRange
    {
        return $passage === null ? null : app(ScriptureReferenceResolver::class)->continuousRange($passage);
    }

    /** Whether each is in the same book as the first and starts no earlier. */
    private static function isInOrder(VerseRange $first, VerseRange ...$then): bool
    {
        return array_all($then, static fn (VerseRange $range): bool => $range->isInBookOf($first) && $range->first >= $first->first);
    }

    private static function canChange(RotaSeriesItem $item, RotaMoveServices $services): bool
    {
        $plan = $services->plans->get($item->rota_service_plan_id ?? 0);

        return $item->rota_service_plan_id === null || ($plan !== null && $services->whyFixed($plan, $item->material) === null);
    }
}
