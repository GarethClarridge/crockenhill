<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RecordingAvailability;
use App\Models\Sermon;
use App\Models\SermonAudioFingerprint;
use App\Services\Media\Audio\LoudnessEnvelope;
use App\Services\Media\Audio\SharedAudioMatcher;
use App\Services\Sermon\SuspectRecordingHold;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Hold two sermons that hold the same audio (video plan W19, check 1).
 *
 * The upload hash stops only byte-identical files. On 2026-11-26 five sermons (284, 205, 271, 283,
 * 526) were found to hold a copy of another sermon's recording, each filed under a passage the audio
 * does not preach. This keeps a loudness fingerprint per sermon, compares a sermon's with every
 * other sermon's at any offset ({@see SharedAudioMatcher}), and holds both sermons of a match for
 * the operator through {@see SuspectRecordingHold}. It withdraws nothing, moves no cut, and
 * cannot catch a wrong file with no twin.
 *
 * Derived, not a verdict: each run raises the hold while the match stands and withdraws it once the
 * audio no longer matches. A sermon already withdrawn for having no recording is not a partner.
 */
class HoldSermonsSharingAudio
{
    public const string CHECK = 'duplicate_audio';

    public function __construct(
        private readonly EmbedSermonVoice $embedder,
        private readonly LoudnessEnvelope $loudness,
        private readonly SharedAudioMatcher $matcher,
        private readonly SuspectRecordingHold $holds,
    ) {}

    /**
     * @return array{partners: list<int>}
     */
    public function __invoke(Sermon $sermon): array
    {
        if ($sermon->hasNoRecording() || blank($sermon->audio_file_path)) {
            return ['partners' => []];
        }

        $fingerprint = $this->fingerprint($sermon);

        if ($fingerprint === null) {
            return ['partners' => []];
        }

        $partners = [];
        $evidence = [];

        $others = SermonAudioFingerprint::query()
            ->where('sermon_id', '!=', $sermon->id)
            ->where('version', LoudnessEnvelope::VERSION)
            ->whereIn('sermon_id', Sermon::query()
                ->where(fn ($query) => $query->whereNull('recording_availability')->orWhere('recording_availability', '!=', RecordingAvailability::NoRecording))
                ->select('id'));

        foreach ($others->lazyById(25) as $other) {
            $match = $this->matcher->match($fingerprint->envelope, $other->envelope);

            if ($match !== null) {
                $partners[] = $other->sermon_id;
                $evidence[$other->sermon_id] = $match['probes'];
            }
        }

        sort($partners);
        $this->apply($sermon, $partners, $evidence);

        return ['partners' => $partners];
    }

    /**
     * The sermon's fingerprint, measured again only when its audio file changed.
     */
    private function fingerprint(Sermon $sermon): ?SermonAudioFingerprint
    {
        $located = $this->embedder->locate($sermon);

        if ($located === null) {
            return null;
        }

        $hash = $this->embedder->hash($located['disk'], $located['path']);
        $existing = SermonAudioFingerprint::query()->where('sermon_id', $sermon->id)->first();

        if ($existing !== null && $existing->audio_sha256 === $hash && $existing->version === LoudnessEnvelope::VERSION) {
            return $existing;
        }

        $envelope = $this->measure($located);

        if ($envelope === null) {
            return null;
        }

        return SermonAudioFingerprint::query()->updateOrCreate(
            ['sermon_id' => $sermon->id],
            ['version' => LoudnessEnvelope::VERSION, 'audio_sha256' => $hash, 'seconds' => intdiv(strlen($envelope), 10), 'envelope' => $envelope],
        );
    }

    /**
     * @param  array{disk: string, path: string}  $located
     */
    private function measure(array $located): ?string
    {
        if (config("filesystems.disks.{$located['disk']}.driver") === 'local') {
            return $this->loudness->fromFile(Storage::disk($located['disk'])->path($located['path']));
        }

        $copy = 'temp/loudness-fingerprint/'.Str::uuid().'.src';
        $local = Storage::disk('local');
        $stream = Storage::disk($located['disk'])->readStream($located['path']);

        if (! is_resource($stream)) {
            return null;
        }

        try {
            $local->makeDirectory(dirname($copy));
            $local->writeStream($copy, $stream);

            return $this->loudness->fromFile($local->path($copy));
        } finally {
            fclose($stream);
            $local->delete($copy);
        }
    }

    /**
     * @param  list<int>  $partners
     * @param  array<int, list<array{r: float, offset_seconds: float}>>  $evidence
     */
    private function apply(Sermon $sermon, array $partners, array $evidence): void
    {
        $previous = $this->partnersHeld($sermon);

        if ($partners === []) {
            $this->holds->lift($sermon, self::CHECK);
        } else {
            $this->holds->raise($sermon, self::CHECK, [
                'key' => implode(',', $partners),
                'partners' => $partners,
                'probes' => $evidence,
            ]);
        }

        foreach ($partners as $partnerId) {
            $partner = Sermon::query()->find($partnerId);

            if ($partner instanceof Sermon) {
                $held = array_values(array_unique([...$this->partnersHeld($partner), $sermon->id]));
                sort($held);
                $this->holds->raise($partner, self::CHECK, ['key' => implode(',', $held), 'partners' => $held, 'probes' => [$sermon->id => $evidence[$partnerId]]]);
            }
        }

        $this->removeReciprocalHolds($sermon->id, array_diff($previous, $partners));
    }

    public function forgetDiscardedFingerprint(Sermon $discarded, Sermon $restored): void
    {
        SermonAudioFingerprint::query()->where('sermon_id', $restored->id)->delete();
        $this->removeReciprocalHolds($restored->id, array_diff($this->partnersHeld($discarded), $this->partnersHeld($restored)));
    }

    /** @param array<int, int> $formerPartnerIds */
    private function removeReciprocalHolds(int $sermonId, array $formerPartnerIds): void
    {
        foreach (Sermon::query()->whereKey($formerPartnerIds)->orderBy('id')->get() as $former) {
            $previous = $this->partnersHeld($former);
            $remaining = array_values(array_diff($previous, [$sermonId]));
            if ($remaining === $previous) {
                continue;
            }

            if ($remaining === []) {
                $this->holds->lift($former, self::CHECK);
            } else {
                $probes = $former->recording_metadata[SuspectRecordingHold::KEY]['checks'][self::CHECK]['probes'] ?? [];
                unset($probes[$sermonId]);
                $this->holds->raise($former, self::CHECK, ['key' => implode(',', $remaining), 'partners' => $remaining, 'probes' => $probes]);
            }
        }
    }

    /**
     * @return list<int>
     */
    private function partnersHeld(Sermon $sermon): array
    {
        $held = $sermon->recording_metadata[SuspectRecordingHold::KEY]['checks'][self::CHECK]['partners'] ?? [];

        return is_array($held) ? array_values(array_map('intval', $held)) : [];
    }
}
