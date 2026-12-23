<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Models\MediaProcessingLog;
use App\Models\User;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class UploadRecordingTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_choosing_a_media_type_reveals_the_file_input(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)
                ->visit('/admin/services/upload-recording')
                ->assertSee('Upload recording')
                ->assertDontSeeIn('main', 'Drop your file here')
                ->select('#mediaType', 'audio')
                ->waitForText('Drop your file here')
                ->assertPresent('input#media-file')
                ->assertSee('Processing starts automatically after the upload finishes.');
        });
    }

    public function test_legacy_sermon_upload_url_redirects_to_the_new_page(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)
                ->visit('/admin/sermon-upload')
                ->waitForLocation('/admin/services/upload-recording')
                ->assertSee('Upload recording');
        });
    }

    public function test_cancelling_a_throttled_upload_stops_transfer_and_never_starts_processing(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $uploadPath = tempnam(sys_get_temp_dir(), 'dusk-upload-');
        $this->assertIsString($uploadPath);
        file_put_contents($uploadPath, str_repeat('audio-data', 1024 * 1024));

        try {
            $this->browse(function (Browser $browser) use ($admin, $uploadPath): void {
                $devTools = new ChromeDevToolsDriver($browser->driver);

                $browser->loginAs($admin)
                    ->visit('/admin/services/upload-recording')
                    ->select('#mediaType', 'audio')
                    ->waitFor('input#media-file')
                    ->script(<<<'JS'
                        window.uploadProgressEvents = 0;
                        window.uploadStartDetails = [];
                        window.addEventListener('livewire-upload-start', (event) => window.uploadStartDetails.push(event.detail));
                        window.addEventListener('livewire-upload-progress', () => window.uploadProgressEvents++);
                    JS);

                $devTools->execute('Network.enable');
                $devTools->execute('Network.emulateNetworkConditions', [
                    'offline' => false,
                    'latency' => 300,
                    'downloadThroughput' => 64 * 1024,
                    'uploadThroughput' => 32 * 1024,
                    'connectionType' => 'cellular3g',
                ]);

                try {
                    $browser->attach('#media-file', $uploadPath)
                        ->waitUsing(10, 100, fn (): bool => count($browser->script('return window.uploadStartDetails;')[0]) > 0);

                    $browser->waitFor('@cancel-upload', 10)
                        ->waitUsing(10, 100, fn (): bool => (int) $browser->script('return window.uploadProgressEvents;')[0] > 0)
                        ->click('@cancel-upload')
                        ->waitFor('input#media-file', 10);
                } finally {
                    $devTools->execute('Network.emulateNetworkConditions', [
                        'offline' => false,
                        'latency' => 0,
                        'downloadThroughput' => -1,
                        'uploadThroughput' => -1,
                        'connectionType' => 'none',
                    ]);
                }

                $settledProgressEvents = (int) $browser->script('return window.uploadProgressEvents;')[0];

                $browser->pause(2000)
                    ->assertPresent('input#media-file');

                $this->assertSame(
                    $settledProgressEvents,
                    (int) $browser->script('return window.uploadProgressEvents;')[0],
                );
            });

            $this->assertSame(0, MediaProcessingLog::query()->count());
        } finally {
            @unlink($uploadPath);
        }
    }

    public function test_a_refused_upload_says_what_happened_and_what_to_do(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->refuseUploads($browser);

            $browser->attach('#media-file', $uploadPath)
                ->waitForText('Your recording was not uploaded.', 10)
                ->assertSee('Nothing has been processed, and the file is still on your computer.')
                ->assertDontSee('Unknown error')
                ->assertDontSee('Processing Status')
                ->assertPresent('input#media-file');
        });

        $this->assertSame(0, MediaProcessingLog::query()->count());
    }

    public function test_the_picker_stays_closed_until_a_failed_upload_has_left_the_queue(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->refuseUploads($browser);
            // A slow line: the server has not yet answered the request that records the failure.
            $browser->script(<<<'JS'
                const send = window.fetch;
                window.fetch = async (...request) => {
                    if (String(request[1]?.body).includes('_uploadErrored')) {
                        await new Promise((resolve) => { window.answerFailure = resolve; });
                    }

                    return send(...request);
                };
            JS);

            $browser->attach('#media-file', $uploadPath)
                ->waitForText('Your recording was not uploaded.', 10)
                ->assertDisabled('#media-file')
                ->assertDisabled('#mediaType')
                ->waitUntil('window.answerFailure !== undefined', 5)
                ->script('window.answerFailure();');

            $browser->waitUntilEnabled('#media-file', 10)
                ->assertEnabled('#mediaType')
                ->assertSee('Your recording was not uploaded.');
        });
    }

    public function test_a_dropped_file_uploads_like_a_chosen_one_and_clears_the_last_failure(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->refuseUploads($browser);

            $browser->attach('#media-file', $uploadPath)
                ->waitForText('Your recording was not uploaded.', 10)
                ->waitUntilEnabled('#media-file', 10);

            // Hold the next upload open, so that it can be seen in progress.
            $browser->script(<<<'JS'
                XMLHttpRequest.prototype.send = function () {};
                const files = new DataTransfer();
                files.items.add(new File(['audio-data'], 'dropped.mp3', { type: 'audio/mpeg' }));
                document.querySelector('#media-file').parentElement
                    .dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: files }));
            JS);

            $browser->waitFor('@cancel-upload', 10)
                ->assertSee('Uploading...')
                ->assertDontSee('Your recording was not uploaded.')
                ->assertDisabled('#media-file')
                ->assertDisabled('#mediaType')
                ->click('@cancel-upload')
                ->waitUntilMissing('@cancel-upload', 10)
                ->waitUntilEnabled('#media-file', 10);
        });
    }

    public function test_losing_the_network_during_an_upload_shows_an_error_and_frees_the_picker(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->countUploadProgressEvents($browser);
            $this->emulateNetwork($browser, uploadThroughput: 32 * 1024);

            try {
                $browser->attach('#media-file', $uploadPath);
                $this->waitForUploadProgress($browser);

                $this->emulateNetwork($browser, offline: true);

                $browser->waitForText('Your recording was not uploaded.', 10)
                    ->assertSee('Check your internet connection, then choose the file again.')
                    ->assertSee('Drop your file here')
                    ->assertMissing('@cancel-upload')
                    ->waitUntilEnabled('#media-file', 10);

                $this->emulateNetwork($browser, uploadThroughput: 32 * 1024);
                $this->countUploadProgressEvents($browser);

                $browser->attach('#media-file', $uploadPath);
                $this->waitForUploadProgress($browser);

                $browser->assertDontSee('Your recording was not uploaded.')
                    ->click('@cancel-upload')
                    ->waitUntilMissing('@cancel-upload', 10);
            } finally {
                $this->emulateNetwork($browser);
            }
        }, megabytes: 10);

        $this->assertSame(0, MediaProcessingLog::query()->count());
    }

    public function test_a_stalled_upload_tells_the_person_and_clears_itself_when_bytes_move_again(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $browser->script('XMLHttpRequest.prototype.send = function () {};');
            $this->shortenStallLimit($browser, 500);

            $browser->attach('#media-file', $uploadPath)
                ->waitForText('The upload has stopped.', 10)
                ->assertVisible('@cancel-upload');

            // Exactly what Livewire sends: the event names neither the component nor the property.
            $browser->script(<<<'JS'
                Alpine.$data(document.querySelector('[x-data^="mediaUploadController"]')).stallLimitMs = 60000;
                document.querySelector('#media-file').dispatchEvent(
                    new CustomEvent('livewire-upload-progress', { bubbles: true, detail: { progress: 40 } })
                );
            JS);

            $browser->waitUntilMissingText('The upload has stopped.', 5)
                ->assertSeeIn('[data-upload-progress-value]', '40')
                ->click('@cancel-upload')
                ->waitUntilMissing('@cancel-upload', 10)
                ->assertSee('Drop your file here');
        });

        $this->assertSame(0, MediaProcessingLog::query()->count());
    }

    public function test_a_slow_upload_that_keeps_moving_is_never_called_stopped(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->countUploadProgressEvents($browser);
            $browser->script(<<<'JS'
                window.uploadCalledStopped = false;
                const upload = Alpine.$data(document.querySelector('[x-data^="mediaUploadController"]'));
                Alpine.effect(() => window.uploadCalledStopped ||= upload.uploadProblem !== null);
            JS);
            $this->emulateNetwork($browser, uploadThroughput: 256 * 1024);

            try {
                $browser->attach('#media-file', $uploadPath);
                $this->waitForUploadProgress($browser);
                // Only now, so that a slow answer before the first byte does not count as a stall.
                $this->shortenStallLimit($browser, 2000);

                $browser->pause(6000)
                    ->assertVisible('@cancel-upload')
                    ->assertDisabled('#media-file')
                    ->assertDisabled('#mediaType')
                    ->assertDontSeeIn('[data-upload-progress-value]', '100')
                    ->assertScript('window.uploadCalledStopped', false)
                    ->assertScript('Number(document.querySelector("[data-upload-progress-value]").textContent) > 0')
                    ->click('@cancel-upload')
                    ->waitUntilMissing('@cancel-upload', 10);

                // The timer goes with the upload: nothing may be reported after a cancel.
                $browser->pause(2500)
                    ->assertScript('window.uploadCalledStopped', false);
            } finally {
                $this->emulateNetwork($browser);
            }
        }, megabytes: 10);
    }

    public function test_terminal_runs_hide_the_picker_but_a_validation_failure_keeps_it_available(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();

        $this->browse(function (Browser $browser) use ($admin): void {
            $browser->loginAs($admin)
                ->visit('/admin/services/upload-recording')
                ->select('#mediaType', 'audio')
                ->waitFor('input#media-file')
                ->script(<<<'JS'
                    const uploadRoot = document.querySelector('[x-data^="mediaUploadController"]');
                    const livewireRoot = uploadRoot.closest('[wire\\:id]');
                    window.mediaUploadWire = Livewire.find(livewireRoot.getAttribute('wire:id'));
                JS);

            foreach (['failed', 'cancelled', 'manual_review'] as $status) {
                $browser->script("window.mediaUploadWire.set('processingId', 'existing-run');");
                $browser->waitUsing(5, 100, fn (): bool => $browser->script('return window.mediaUploadWire.processingId;')[0] === 'existing-run');
                $browser->script("window.mediaUploadWire.set('status', '{$status}');");
                $browser->waitUntilMissing('input#media-file', 5);
            }

            $browser->script("window.mediaUploadWire.set('processingId', null);");
            $browser->waitUsing(5, 100, fn (): bool => $browser->script('return window.mediaUploadWire.processingId;')[0] === null);
            $browser->script("window.mediaUploadWire.set('status', 'failed');");
            $browser->waitFor('input#media-file', 5);
        });
    }

    /**
     * Opens the upload page as an administrator with "Audio only" chosen, and a file ready to attach.
     *
     * @param  callable(Browser, string): void  $callback
     */
    private function browseWithAudioFile(callable $callback, int $megabytes = 1): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $uploadPath = tempnam(sys_get_temp_dir(), 'dusk-upload-');
        $this->assertIsString($uploadPath);
        file_put_contents($uploadPath, str_repeat('audio-data', $megabytes * 1024 * 100));

        try {
            $this->browse(function (Browser $browser) use ($admin, $callback, $uploadPath): void {
                $browser->loginAs($admin)
                    ->visit('/admin/services/upload-recording')
                    ->select('#mediaType', 'audio')
                    ->waitFor('input#media-file');

                $callback($browser, $uploadPath);
            });
        } finally {
            @unlink($uploadPath);
        }
    }

    /**
     * Without its signature the upload address answers 401. Livewire treats that and a 413 alike.
     */
    private function refuseUploads(Browser $browser): void
    {
        $browser->script(<<<'JS'
            const open = XMLHttpRequest.prototype.open;
            XMLHttpRequest.prototype.open = function (method, url, ...rest) {
                return open.call(this, method, url.includes('upload-file') ? url.split('?')[0] : url, ...rest);
            };
        JS);
    }

    private function countUploadProgressEvents(Browser $browser): void
    {
        $browser->script(<<<'JS'
            window.uploadProgressEvents = 0;
            window.addEventListener('livewire-upload-progress', () => window.uploadProgressEvents++);
        JS);
    }

    private function waitForUploadProgress(Browser $browser): void
    {
        $browser->waitUsing(15, 100, fn (): bool => (int) $browser->script('return window.uploadProgressEvents;')[0] > 0);
    }

    /**
     * Puts the browser on a slow line or takes it offline. With no arguments, the line is normal again.
     */
    private function emulateNetwork(Browser $browser, bool $offline = false, int $uploadThroughput = -1): void
    {
        $devTools = new ChromeDevToolsDriver($browser->driver);
        $devTools->execute('Network.enable');
        $devTools->execute('Network.emulateNetworkConditions', [
            'offline' => $offline,
            'latency' => 0,
            'downloadThroughput' => -1,
            'uploadThroughput' => $uploadThroughput,
        ]);
    }

    private function shortenStallLimit(Browser $browser, int $milliseconds): void
    {
        $browser->script(<<<JS
            Alpine.\$data(document.querySelector('[x-data^="mediaUploadController"]')).stallLimitMs = {$milliseconds};
        JS);
    }
}
