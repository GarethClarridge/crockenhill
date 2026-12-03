<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Services\Sermon\SuspectRecordingHold;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes a named verdict onto a sermon as an automatic name, or flags it for a person.
 *
 * Shared by `speakers:name --apply` and the weekly `IdentifySpeaker` job. The source is re-read
 * under a row lock: naming takes minutes, and a name a tag or a person confirmed in the meantime
 * must never be overwritten by a result computed before it existed. The source `speaker_model`
 * marks the name as automatic, so the voice library (which trusts only `id3` and `manual`) never
 * takes it as reference.
 */
class ApplySpeakerNaming
{
    /**
     * @return array<string, mixed>|null What the row held before (for an undo file), or null when nothing was written
     */
    public function name(Sermon $sermon, SpeakerNamingVerdict $verdict): ?array
    {
        $preacher = $verdict->preacherId === null ? null : Preacher::query()->find($verdict->preacherId);

        if (! $preacher instanceof Preacher) {
            return null;
        }

        $before = DB::transaction(function () use ($sermon, $verdict, $preacher): ?array {
            $current = $this->lockUnconfirmed($sermon);

            if (! $current instanceof Sermon) {
                return null;
            }

            $before = [
                'id' => $current->id,
                'preacher' => $current->getRawOriginal('preacher'),
                'preacher_id' => $current->preacher_id,
                'preacher_source' => $current->getRawOriginal('preacher_source'),
                'preacher_confidence' => $current->preacher_confidence,
                'needs_preacher_review' => (bool) $current->needs_preacher_review,
                'naming' => $verdict->toArray(),
            ];

            $current->forceFill([
                'preacher_id' => $preacher->id,
                'preacher' => $preacher->name,
                'preacher_source' => PreacherSource::SpeakerModel,
                'preacher_confidence' => $verdict->voiceSimilarity,
                'needs_preacher_review' => app(SuspectRecordingHold::class)->unreviewedChecks($current) !== [],
            ])->save();

            return $before;
        });

        if ($before !== null) {
            Cache::forget('admin_preacher_list');
            Cache::forget('public_preacher_list');
        }

        return $before;
    }

    /**
     * Record that the speaker is not yet known, without inventing an answer: the name fields stay
     * as they were and the sermon is flagged for a person.
     */
    public function flagForReview(Sermon $sermon, ?float $voiceSimilarity): bool
    {
        return DB::transaction(function () use ($sermon, $voiceSimilarity): bool {
            $current = $this->lockUnconfirmed($sermon);

            if (! $current instanceof Sermon) {
                return false;
            }

            $current->forceFill([
                'preacher_confidence' => $voiceSimilarity,
                'needs_preacher_review' => true,
            ])->save();

            return true;
        });
    }

    private function lockUnconfirmed(Sermon $sermon): ?Sermon
    {
        $confirmed = [PreacherSource::Id3->value, PreacherSource::Manual->value];

        return Sermon::query()
            ->whereKey($sermon->id)
            ->where(fn (Builder $query) => $query->whereNull('preacher_source')->orWhereNotIn('preacher_source', $confirmed))
            ->lockForUpdate()
            ->first();
    }
}
