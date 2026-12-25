<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Http\Controllers\Controller;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\TalkReplacementApproval;
use App\Services\HistoricMedia\HistoricStagingUrlGuard;
use App\Support\Path;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ServiceSectionCandidateMediaController extends Controller
{
    public function serveAudio(ServiceSection $serviceSection): RedirectResponse|BinaryFileResponse
    {
        return $this->serveAsset($serviceSection, false);
    }

    public function serveVideo(ServiceSection $serviceSection): RedirectResponse|BinaryFileResponse
    {
        return $this->serveAsset($serviceSection, true);
    }

    /**
     * Authorise, then redirect to the candidate's storage URL.
     *
     * Candidates live on the sermon disk rather than in a local private
     * directory, so streaming them through the application would mean pulling
     * every byte back out of the object store on each request. The admin guard
     * on the route and the published-section check below stay the entry gate,
     * and the keys carry a component that cannot be derived from the section id
     * so they cannot be walked (see PrepareSectionPublicationCandidates).
     */
    private function serveAsset(ServiceSection $serviceSection, bool $video): RedirectResponse|BinaryFileResponse
    {
        if ($serviceSection->publication_status === ServiceSectionPublicationStatus::Published
            || $serviceSection->published_sermon_id !== null || request()->hasAny(['candidate', 'release'])) {
            $review = TalkReplacementApproval::pendingReview($serviceSection);
            abort_unless($review !== null && request()->query('candidate') === $review['candidate_id']
                && ServiceSection::query()->notSuperseded()->notExcluded()->whereKey($serviceSection)->exists(), 404);
        }

        $path = $video ? $serviceSection->extracted_video_path : $serviceSection->extracted_audio_path;
        $disk = $serviceSection->extractedAssetDisk();
        if (request()->has('release')) {
            $release = $serviceSection->publishedSermon;
            abort_unless($release?->publication_state === SermonPublicationState::Published
                && request()->query('release') === (string) $release->id
                && $release->assetDisk() === 'public' && config('filesystems.disks.public.driver') === 'local', 404);
            $path = $video ? $release->video_file_path : $release->audio_file_path;
            $disk = 'public';
        }

        if (! is_string($path) || $path === '' || Path::isUnsafe($path)) {
            abort(404, 'Candidate media not found.');
        }

        $quarantine = (string) config('media-processing.storage.historic_quarantine_disk', '');

        // An import records no disk on its sections, but it always writes their files to quarantine.
        if (! request()->has('release') && blank($serviceSection->asset_disk)
            && $serviceSection->processingLog->isImportedFromHistoricBundle()) {
            $disk = $quarantine;
        }

        if ($quarantine !== '' && $disk === $quarantine && $disk !== config('media-processing.storage.historic_staging_disk')) {
            return $this->streamFromQuarantine($disk, $path);
        }

        /**
         * While a historic batch has the media disks pointed at private
         * staging, candidates are unpromoted output under keys that belong to
         * production rows. There is no URL to redirect to that would be safe to
         * hand out, so the asset is simply not available over HTTP.
         */
        abort_if(
            HistoricStagingUrlGuard::isStagingDisk($disk),
            404,
            'Candidate media is held in private historic staging.',
        );

        if (! Storage::disk($disk)->exists($path)) {
            abort(404, 'Candidate media not found.');
        }

        // Sail's static server ignores byte ranges. Let Symfony handle local seeks.
        if ($disk === 'public' && config('filesystems.disks.public.driver') === 'local' && request()->hasHeader('Range')) {
            return response()->file(Storage::disk($disk)->path($path), ['Cache-Control' => 'private, no-store'])
                ->setPrivate();
        }

        return redirect()
            ->to(Storage::disk($disk)->url($path))
            ->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /**
     * Imported recordings wait in quarantine for their release, and an administrator may hear them
     * there. They have no URL, so the file is sent from this guarded route instead.
     */
    private function streamFromQuarantine(string $disk, string $path): BinaryFileResponse
    {
        abort_unless(
            config("filesystems.disks.{$disk}.driver") === 'local' && Storage::disk($disk)->exists($path),
            404,
            'Candidate media not found.',
        );

        return response()->file(Storage::disk($disk)->path($path), ['Cache-Control' => 'private, no-store'])
            ->setPrivate();
    }
}
