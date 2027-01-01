<?php

declare(strict_types=1);

namespace App\Livewire\Admin\ChurchServices;

use App\Data\ScriptureSpan;
use App\Enums\MediaOutputKind;
use App\Enums\SongScriptureSource;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Models\SongVideo;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Song\SongFamiliarityQuery;
use App\Services\Song\SongUsageQuery;
use App\Services\Song\SongVideoService;
use App\Traits\SanitizesLogData;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Component;

class ShowSong extends Component
{
    use SanitizesLogData, WithAdminAuthorization, WithNotifications;

    public Song $song;

    public string $newPassages = '';

    public function mount(Song $song): void
    {
        $this->song = $song->load([
            'authors' => fn ($query) => $query->orderBy('display_name'),
            'books' => fn ($query) => $query->orderBy('name')->orderBy('song_book_song.entry'),
        ]);
    }

    public function render(SongVideoService $songVideoService, SongUsageQuery $songUsageQuery, SongFamiliarityQuery $songFamiliarityQuery): View
    {
        $importMetadata = is_array($this->song->import_metadata ?? null) ? $this->song->import_metadata : [];
        $parseWarnings = is_array($importMetadata['lyrics_parse_warnings'] ?? null) ? $importMetadata['lyrics_parse_warnings'] : [];
        /** @var array<string, mixed> $stats */
        $stats = (array) ($this->usageBaseQuery($songUsageQuery)
            ->selectRaw('COUNT(*) AS usage_count')
            ->selectRaw('MAX(used_on) AS last_used_date')
            ->first() ?? []);

        $usageCount = is_numeric($stats['usage_count'] ?? null) ? (int) $stats['usage_count'] : 0;
        $lastUsedDate = is_string($stats['last_used_date'] ?? null) ? $stats['last_used_date'] : null;
        $usageByYear = $this->usageBaseQuery($songUsageQuery)
            ->selectRaw('YEAR(used_on) AS year, COUNT(*) AS count')
            ->groupByRaw('YEAR(used_on)')
            ->orderByRaw('YEAR(used_on)')
            ->get()
            ->map(fn (object $row): array => ['year' => (int) $row->year, 'count' => (int) $row->count])
            ->values()
            ->all();

        $videos = $this->song->videos()->with('churchService')->get()
            ->map(fn (SongVideo $video): array => [
                'id' => $video->id,
                'url' => $songVideoService->getVideoUrl($video),
                'recorded_date' => $video->recorded_date?->format('j M Y'),
                'duration' => $video->duration,
                'is_featured' => $video->is_featured,
                'quiet_recording' => $video->quiet_recording,
                'is_audio' => $video->media_kind === MediaOutputKind::Audio,
            ])
            ->all();

        $passages = SongScriptureReference::uniquePassages($this->song->scriptureReferences()->get());

        return view('livewire.admin.church-services.show-song', [
            'curatedPassages' => $passages->where('source', SongScriptureSource::Curated),
            'suggestedPassages' => $passages->where('source', SongScriptureSource::Ai),
            'importMetadata' => $importMetadata,
            'parseWarnings' => $parseWarnings,
            'usageCount' => $usageCount,
            'lastUsedDate' => $lastUsedDate,
            'usageByYear' => $usageByYear,
            'familiarity' => $songFamiliarityQuery->forSong($this->song),
            'videos' => $videos,
        ])->layout('layouts.admin', [
            'title' => $this->song->title,
            'heading' => $this->song->title,
        ]);
    }

    /** Link the typed Bible passages to this song by hand. */
    public function addPassages(ScriptureReferenceResolver $resolver): void
    {
        $this->authorizeAdmin();
        $this->validate(['newPassages' => ['required', 'string', 'max:200']], attributes: ['newPassages' => 'passage']);

        $spans = $resolver->spans($this->newPassages);

        if ($spans === []) {
            $this->addError('newPassages', 'That is not a Bible passage we recognise. Include the chapter, such as "Psalm 23" or "John 10:11-18".');

            return;
        }

        foreach ($spans as $span) {
            $this->linkByHand($span);
        }

        $this->newPassages = '';
        $this->success('Linked to '.implode(', ', array_map(fn (ScriptureSpan $span): string => $span->reference, $spans)).'.');
    }

    /** Turn a suggested passage into one added by hand. */
    public function acceptPassage(int $referenceId): void
    {
        $this->authorizeAdmin();

        $suggestion = $this->song->scriptureReferences()->find($referenceId);

        if ($suggestion === null) {
            $this->error('That suggestion has gone. The list now shows the latest.');

            return;
        }

        $this->linkByHand(new ScriptureSpan($suggestion->reference, $suggestion->start_verse, $suggestion->end_verse));
        $this->success("Linked to {$suggestion->reference}.");
    }

    /** Unlink a passage, whether added by hand or suggested. */
    public function removePassage(int $referenceId): void
    {
        $this->authorizeAdmin();

        $reference = $this->song->scriptureReferences()->find($referenceId);

        if ($reference === null) {
            return;
        }

        // A suggestion of the same passage goes too, or it would take the removed link's place.
        $this->song->scriptureReferences()
            ->where('start_verse', $reference->start_verse)
            ->where('end_verse', $reference->end_verse)
            ->delete();
        $this->success("Removed {$reference->reference}.");
    }

    private function linkByHand(ScriptureSpan $span): void
    {
        $this->song->scriptureReferences()->firstOrCreate([
            'source' => SongScriptureSource::Curated,
            'start_verse' => $span->startVerse,
            'end_verse' => $span->endVerse,
        ], ['reference' => $span->reference]);
    }

    /**
     * @throws ModelNotFoundException
     */
    public function featureVideo(int $videoId): void
    {
        $this->authorizeAdmin();

        $video = SongVideo::query()->where('song_id', $this->song->id)->findOrFail($videoId);
        app(SongVideoService::class)->featureVideo($video);
    }

    /**
     * @throws ModelNotFoundException
     */
    public function unfeatureVideo(int $videoId): void
    {
        $this->authorizeAdmin();

        $video = SongVideo::query()->where('song_id', $this->song->id)->findOrFail($videoId);
        app(SongVideoService::class)->unfeatureVideo($video);
    }

    /**
     * Mark or clear a clip as recorded partly very quietly (register E25), which its song and
     * service pages then say. The pipeline sets it for an opening far quieter than the song and
     * keeps a flag set here when the clip is cut again.
     *
     * @throws ModelNotFoundException
     */
    public function toggleQuietRecording(int $videoId): void
    {
        $this->authorizeAdmin();

        $video = SongVideo::query()->where('song_id', $this->song->id)->findOrFail($videoId);
        $video->forceFill(['quiet_recording' => ! $video->quiet_recording])->save();
    }

    /**
     * Delete a video associated with the song.
     *
     * Security: Log data is sanitized to prevent log injection from user-controlled metadata.
     *
     * @throws ModelNotFoundException
     */
    public function deleteVideo(int $videoId): void
    {
        $this->authorizeAdmin();

        $video = SongVideo::query()->where('song_id', $this->song->id)->findOrFail($videoId);

        Log::warning('Song video deleted by admin', $this->sanitizeArrayForLog([
            'admin_id' => auth()->id(),
            'video_id' => $video->id,
            'song_id' => $this->song->id,
            'song_title' => (string) $this->song->title,
        ]));

        app(SongVideoService::class)->deleteVideo($video);
    }

    private function usageBaseQuery(SongUsageQuery $songUsageQuery): Builder
    {
        return $songUsageQuery->occurrences(publicOnly: false)
            ->where('song_id', $this->song->id);
    }
}
