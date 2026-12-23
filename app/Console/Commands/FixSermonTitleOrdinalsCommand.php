<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Sermon;
use App\Support\SermonTitleCase;
use Illuminate\Console\Command;

/**
 * Repairs stored sermon and talk titles such as "Sunday 28Th June".
 *
 * Titles cut from filenames were title-cased with `Str::title()`, which
 * capitalised ordinal suffixes. New titles are right; this repairs the rows
 * created before that.
 *
 * Do not apply between a historic production census and its batch: the census
 * hashes each whole sermon row, including `title` and `updated_at`, so the
 * batch would refuse a repaired sermon.
 *
 * Each row is saved normally, so the model's observers run. A save also
 * refreshes the stored preacher name from its profile, may link an unlinked
 * preacher name, and re-syncs the reference text from its passage; the dry run
 * does not show those changes. Slugs are not touched, and a title already drawn
 * into a thumbnail is not redrawn.
 *
 * Deletion trigger: remove after the reviewed production apply, one clean dry
 * run after it, and the agreed rollback window.
 */
class FixSermonTitleOrdinalsCommand extends Command
{
    protected $signature = 'sermons:fix-title-ordinals
                            {--sermon=* : Limit to these sermon IDs}
                            {--apply : Write changes (default: dry-run)}';

    protected $description = 'Lowercase the ordinal suffixes in sermon and talk titles, such as "28Th" to "28th"';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        /** @var list<string> $sermonIds */
        $sermonIds = (array) $this->option('sermon');

        $rows = [];

        // Compared in PHP: the title column's collation ignores case.
        $sermons = Sermon::query()
            ->when($sermonIds !== [], fn ($query) => $query->whereIn('id', $sermonIds))
            ->lazyById();

        foreach ($sermons as $sermon) {
            $newTitle = SermonTitleCase::lowercaseOrdinals($sermon->title);

            if ($newTitle === $sermon->title) {
                continue;
            }

            $rows[] = [
                $sermon->id,
                $sermon->content_type->value,
                $sermon->date->toDateString(),
                $sermon->title,
                $newTitle,
            ];

            if ($apply) {
                $sermon->title = $newTitle;
                $sermon->save();
            }
        }

        if ($rows === []) {
            $this->info('No sermon or talk titles need changing.');

            return self::SUCCESS;
        }

        $this->table(['id', 'type', 'date', 'title now', 'new title'], $rows);
        $this->info(sprintf('%s %d sermon(s) and talk(s).', $apply ? 'Renamed' : 'Would rename', count($rows)));

        if (! $apply) {
            $this->comment('No changes written. Re-run with --apply to persist.');
        }

        return self::SUCCESS;
    }
}
