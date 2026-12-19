<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ChurchServiceItem;
use App\Models\ServiceSection;
use App\Services\ChurchService\ReplacedItemSectionLinks;
use Illuminate\Console\Command;

/**
 * Moves section links that projections left on soft-deleted items before
 * {@see ReplacedItemSectionLinks} ran inside the persister. The 19 December email replay left
 * 171 such links on 41 local runs, 75 with a named successor. Moving a link writes one column on
 * the section and queues nothing. Without --apply it only reports.
 *
 * Delete once it has been applied locally and in production and a dry run reports no moves.
 */
class MoveSectionLinksOffReplacedItemsCommand extends Command
{
    protected $signature = 'service:move-section-links-off-replaced-items
                            {--apply : Move the links the dry run reports}';

    protected $description = 'Re-point sections linked to replaced service items at the item that replaced them';

    public function handle(ReplacedItemSectionLinks $links): int
    {
        $services = ChurchServiceItem::onlyTrashed()
            ->whereIn('id', ServiceSection::query()->whereNotNull('church_service_item_id')->select('church_service_item_id'))
            ->distinct()
            ->orderBy('church_service_id')
            ->pluck('church_service_id');
        $apply = (bool) $this->option('apply');
        $rows = [];

        foreach ($services as $serviceId) {
            foreach ($links->move((int) $serviceId, $apply) as $move) {
                $rows[] = [$serviceId, $move['run_id'], $move['section_id'], $move['from_item_id'], $move['to_item_id']];
            }
        }

        $this->table(['Service', 'Run', 'Section', 'From item', 'To item'], $rows);
        $this->info(sprintf('%s %d links on %d services checked.', $apply ? 'Moved' : 'Would move', count($rows), $services->count()));

        return self::SUCCESS;
    }
}
