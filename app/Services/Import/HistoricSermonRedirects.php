<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\SermonPublicationState;
use App\Models\HistoricImportOperation;
use App\Models\Sermon;
use App\Models\SermonRedirect;
use App\Services\HistoricMedia\ProductionSermonBinding;
use App\Services\Public\SitemapService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The sermons a release absorbs, and their rollback.
 *
 * A service recorded on two sides of a cassette was two public sermons; cut as one service it is
 * one. Release names each absorbed sermon and the sermon that absorbs it in its signed
 * authorisation. Applying one withdraws the absorbed sermon from every public list, feed, sitemap
 * and search (it is quarantined, not deleted) and makes every URL that named it lead to its
 * survivor. Rolling back puts the absorbed sermon back in the state it had and marks the redirect
 * rolled back; nothing else about either sermon changes.
 *
 * A rolled-back redirect is kept, not deleted (review finding 11, 2026-11-23). Deleting it left a retry of the
 * completed batch nothing to find, so the retry absorbed the restored sermon again. A batch never re-applies a
 * redirect it rolled back; a later batch may take the sermon over. Rollback regenerates the served sitemap, which is
 * otherwise a file refreshed daily; the release does the same when it finishes.
 *
 * Deletion trigger: delete with {@see HistoricSermonPublicationService} once the accepted public
 * release and rollback observation window have closed. The `sermon_redirects` rows and the
 * redirect middleware stay: the URLs they answer for are permanent.
 */
final class HistoricSermonRedirects
{
    public function __construct(
        private readonly HistoricImportJournal $journal,
        private readonly SitemapService $sitemap,
    ) {}

    /**
     * Refuse a batch whose redirects cannot all be applied, before anything is published.
     *
     * @param  list<array{from_sermon_id: int, to_sermon_id: int}>  $redirects
     * @param  iterable<Sermon>  $releasedSermons
     */
    public function assertApplicable(HistoricImportOperation $operation, string $batchKey, array $redirects, iterable $releasedSermons): void
    {
        $this->assertProved($redirects, $releasedSermons);

        foreach ($redirects as $redirect) {
            $existing = SermonRedirect::query()->where('from_sermon_id', $redirect['from_sermon_id'])->first();

            if ($existing instanceof SermonRedirect && $existing->rolled_back_at !== null && ! $this->sameBatch($existing, $operation, $batchKey)) {
                // Another batch's rollback restored it; this batch may absorb it afresh.
                $existing = null;
            }

            if ($existing instanceof SermonRedirect) {
                if ($existing->to_sermon_id !== $redirect['to_sermon_id']
                    || $existing->historic_import_operation_id !== $operation->id
                    || $existing->release_batch_key !== $batchKey) {
                    throw new RuntimeException("Sermon {$redirect['from_sermon_id']} is already absorbed elsewhere.");
                }

                continue;
            }

            $from = Sermon::query()->find($redirect['from_sermon_id']);

            if (! $from instanceof Sermon || $from->publication_state !== SermonPublicationState::Published) {
                throw new RuntimeException("Sermon {$redirect['from_sermon_id']} is not a published sermon this batch can absorb.");
            }
        }
    }

    /**
     * The signed redirects must be exactly the pairs the import proved (review blocker 2, 2026-11-23).
     *
     * The signature says who approved the list, not that the list is right: on its own it let a batch
     * absorb any published sermon, from any occasion. The import binds each absorbed row against the
     * production census and records it on the survivor's latest replacement
     * ({@see ProductionSermonBinding}), so the pairs a batch may redirect
     * are those of the sermons it releases. An omitted, swapped or unrelated pair is refused.
     *
     * @param  list<array{from_sermon_id: int, to_sermon_id: int}>  $redirects
     * @param  iterable<Sermon>  $releasedSermons
     */
    private function assertProved(array $redirects, iterable $releasedSermons): void
    {
        $proved = [];

        foreach ($releasedSermons as $sermon) {
            $history = $sermon->getAttribute('media_replacement_history');
            $latest = is_array($history) && $history !== [] ? $history[array_key_last($history)] : null;

            foreach ((array) ($latest['absorbed_sermon_ids'] ?? []) as $absorbedId) {
                $proved[] = "{$absorbedId}>{$sermon->id}";
            }
        }

        $signed = array_map(static fn (array $redirect): string => "{$redirect['from_sermon_id']}>{$redirect['to_sermon_id']}", $redirects);
        sort($proved);
        sort($signed);

        if ($signed !== $proved) {
            throw new RuntimeException(
                'The signed redirects are not the absorbed pairs this batch\'s import proved: signed ['
                .implode(', ', $signed).'], proved ['.implode(', ', $proved).'].',
            );
        }
    }

    /**
     * Apply each redirect once. A retried batch finds its own redirects and leaves them be.
     *
     * @param  list<array{from_sermon_id: int, to_sermon_id: int}>  $redirects
     */
    public function apply(HistoricImportOperation $operation, string $batchKey, array $redirects): void
    {
        foreach ($redirects as $redirect) {
            DB::transaction(function () use ($operation, $batchKey, $redirect): void {
                $existing = SermonRedirect::query()->where('from_sermon_id', $redirect['from_sermon_id'])->lockForUpdate()->first();

                // Applied already, or rolled back by this batch: a retry leaves both as they are.
                if ($existing instanceof SermonRedirect && ($existing->rolled_back_at === null || $this->sameBatch($existing, $operation, $batchKey))) {
                    return;
                }

                $from = Sermon::query()->whereKey($redirect['from_sermon_id'])->lockForUpdate()->firstOrFail();
                $to = Sermon::query()->whereKey($redirect['to_sermon_id'])->firstOrFail();

                if ($to->publication_state !== SermonPublicationState::Published) {
                    throw new RuntimeException("Sermon {$to->id} was not released, so sermon {$from->id} was not absorbed into it.");
                }

                ($existing ?? new SermonRedirect)->forceFill([
                    'from_sermon_id' => $from->id,
                    'to_sermon_id' => $to->id,
                    'historic_import_operation_id' => $operation->id,
                    'release_batch_key' => $batchKey,
                    'prior_publication_state' => $from->publication_state,
                    'reason' => SermonRedirect::ReasonAbsorbedPart,
                    'rolled_back_at' => null,
                ])->save();

                // Saved through the model so its observers drop the cached public lists and feed.
                $from->forceFill(['publication_state' => SermonPublicationState::Quarantined])->save();

                $this->journal->append($operation, 'sermon_absorbed', [
                    'batch_key' => $batchKey,
                    'from_sermon_id' => $from->id,
                    'to_sermon_id' => $to->id,
                ]);
            });
        }
    }

    /**
     * Undo every redirect a batch applied, restoring each absorbed sermon's prior state. A second rollback finds
     * nothing left to undo, so a decision taken about the sermon since is never overwritten.
     *
     * @return int the number of redirects removed
     */
    public function rollBack(HistoricImportOperation $operation, string $batchKey): int
    {
        $redirects = SermonRedirect::query()
            ->where('historic_import_operation_id', $operation->id)
            ->where('release_batch_key', $batchKey)
            ->active()
            ->orderBy('id')
            ->get();

        foreach ($redirects as $redirect) {
            DB::transaction(function () use ($operation, $batchKey, $redirect): void {
                $from = Sermon::query()->whereKey($redirect->from_sermon_id)->lockForUpdate()->firstOrFail();
                $from->forceFill(['publication_state' => $redirect->prior_publication_state])->save();
                $redirect->forceFill(['rolled_back_at' => now()])->save();

                $this->journal->append($operation, 'sermon_absorption_rolled_back', [
                    'batch_key' => $batchKey,
                    'from_sermon_id' => $from->id,
                    'to_sermon_id' => $redirect->to_sermon_id,
                ]);
            });
        }

        if ($redirects->isNotEmpty()) {
            $this->sitemap->generate();
        }

        return $redirects->count();
    }

    private function sameBatch(SermonRedirect $redirect, HistoricImportOperation $operation, string $batchKey): bool
    {
        return $redirect->historic_import_operation_id === $operation->id && $redirect->release_batch_key === $batchKey;
    }
}
