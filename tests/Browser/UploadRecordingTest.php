<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Processing\MediaValidationService;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DuskTestCase;
use Tests\Support\RecordingFixture;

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

    #[DataProvider('waysToGiveAFile')]
    public function test_a_file_over_the_limit_is_refused_before_any_of_it_is_sent(string $way): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath) use ($way): void {
            $this->recordUploadRequests($browser);
            $this->reportEveryFileAs($browser, $this->limitInBytes(MediaType::Audio) + 1);

            // Twice, because the input must be empty again for the same file to be noticed.
            foreach ([1, 2] as $attempt) {
                $this->giveFile($browser, $way, $uploadPath);

                $browser->waitForText('Your recording is too big.', 5)
                    ->assertSeeIn('[data-oversized-file]', basename($uploadPath))
                    ->assertSeeIn('[role="alert"]:has([data-oversized-file])', '100.00 MB')
                    ->pause(1500);

                $this->assertSame([], $browser->script('return window.uploadRequests;')[0], "Attempt {$attempt} sent something.");

                $browser->assertMissing('@cancel-upload')
                    ->assertDontSee('Uploading...')
                    ->assertSee('Drop your file here')
                    ->assertInputValue('#media-file', '')
                    ->assertEnabled('#media-file')
                    ->assertEnabled('#mediaType');
            }

            $this->reportEveryFileAs($browser, $this->limitInBytes(MediaType::Audio));
            $this->giveFile($browser, $way, $uploadPath);

            $browser->waitFor('@cancel-upload', 10)
                ->waitUntil('window.uploadRequests.includes("file")', 10)
                ->assertDontSee('Your recording is too big.')
                ->click('@cancel-upload')
                ->waitUntilMissing('@cancel-upload', 10);
        });

        $this->assertSame(0, MediaProcessingLog::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function waysToGiveAFile(): array
    {
        return ['chosen' => ['chosen'], 'dropped' => ['dropped']];
    }

    public function test_the_size_limit_follows_the_media_type(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->recordUploadRequests($browser);
            $this->reportEveryFileAs($browser, $this->limitInBytes(MediaType::Audio) + 1);

            $browser->attach('#media-file', $uploadPath)
                ->waitForText('Your recording is too big.', 5)
                ->select('#mediaType', 'video')
                ->waitForText('Maximum file size: 1.00 GB', 10)
                ->assertDontSee('Your recording is too big.')
                ->attach('#media-file', $uploadPath)
                ->waitFor('@cancel-upload', 10)
                ->waitUntil('window.uploadRequests.includes("file")', 10)
                ->click('@cancel-upload')
                ->waitUntilMissing('@cancel-upload', 10)
                ->select('#mediaType', 'audio')
                ->waitForText('Maximum file size: 100.00 MB', 10)
                ->script('window.uploadRequests = [];');

            $browser->attach('#media-file', $uploadPath)
                ->waitForText('Your recording is too big.', 5)
                ->assertSeeIn('[role="alert"]:has([data-oversized-file])', '100.00 MB')
                ->pause(1500)
                ->assertMissing('@cancel-upload');

            $this->assertSame([], $browser->script('return window.uploadRequests;')[0]);
        });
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

    public function test_the_bar_moves_without_asking_the_server_for_anything(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $this->recordServerCalls($browser);
            $this->countUploadProgressEvents($browser);
            $this->emulateNetwork($browser, uploadThroughput: 256 * 1024);

            try {
                $browser->attach('#media-file', $uploadPath);
                $this->waitForUploadProgress($browser);
                $browser->assertSeeIn('[data-upload-file-name]', basename($uploadPath))
                    ->script('window.serverCalls = [];');

                $browser->waitUntil('Number(document.querySelector("[data-upload-progress-value]").textContent) >= 10', 15)
                    ->assertScript('document.querySelector("[data-upload-progress-bar]").getAttribute("aria-valuenow") === document.querySelector("[data-upload-progress-value]").textContent')
                    ->assertScript('document.querySelector("[data-upload-progress-bar]").style.width === document.querySelector("[data-upload-progress-value]").textContent + "%"')
                    ->assertScript('window.uploadProgressEvents > 1')
                    ->assertScript('window.serverCalls.length', 0)
                    ->click('@cancel-upload')
                    ->waitUntilMissing('@cancel-upload', 10);
            } finally {
                $this->emulateNetwork($browser);
            }
        }, megabytes: 10);
    }

    public function test_processing_updates_are_shown_one_request_at_a_time_and_stop_when_the_run_ends(): void
    {
        $run = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Processing, 'current_step' => 'transcription']);

        $this->browseWithAudioFile(function (Browser $browser) use ($run): void {
            $this->fakeProcessingUpdates($browser);
            $this->recordServerCalls($browser);
            $this->showRun($browser, $run);

            // A burst while the first request is away costs one more request, not one each.
            $browser->script(<<<'JS'
                window.serverCalls = [];
                [10, 20, 30, 40, 50].forEach((progress) => window.sendUpdate({ status: 'processing', current_step: 'transcription', progress_percentage: progress }));
            JS);
            $browser->waitUntil('window.serverCalls.filter((body) => body.includes("checkProcessingStatus")).length === 2', 10)
                ->pause(1000)
                ->assertScript('window.serverCalls.length', 2)
                ->assertScript('window.streams.length', 1)
                ->assertScript('window.streams[0].readyState', 1);

            // The same news again, as after a reconnection, is not worth a request.
            $browser->script("window.sendUpdate({ status: 'processing', current_step: 'transcription', progress_percentage: 50 });");
            $browser->pause(500)->assertScript('window.serverCalls.length', 2);

            $run->update(['status' => ProcessingStatus::Completed, 'completed_at' => now()]);
            $browser->script("window.sendUpdate({ status: 'completed', current_step: 'completed', progress_percentage: 100 });");

            $browser->waitForText('Processing completed successfully!', 10)
                ->assertScript('window.streams.length', 1)
                ->assertScript('window.streams[0].readyState', 2)
                ->press('Upload Another File')
                ->waitForText('Drop your file here', 10)
                ->assertEnabled('#media-file')
                ->assertMissing('@cancel-upload');

            // The next run is followed afresh.
            $this->showRun($browser, MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Processing]));
            $browser->assertScript('window.streams.length', 2);
        });
    }

    public function test_a_refused_processing_stream_is_opened_again(): void
    {
        $run = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Processing]);

        $this->browseWithAudioFile(function (Browser $browser) use ($run): void {
            $this->fakeProcessingUpdates($browser);
            $this->showRun($browser, $run);

            // The browser is already reconnecting by itself here, so a second stream would be one too many.
            $browser->script(<<<'JS'
                const wait = window.setTimeout;
                window.setTimeout = (callback, delay) => wait(callback, delay === 30000 ? 50 : delay);
                window.streams[0].readyState = 0;
                window.streams[0].onerror();
            JS);
            $browser->pause(500)->assertScript('window.streams.length', 1);

            $browser->script('window.streams[0].readyState = 2; window.streams[0].onerror();');
            $browser->waitUntil('window.streams.length === 2', 5);
        });
    }

    public function test_leaving_during_an_upload_asks_first_and_then_stops_the_transfer(): void
    {
        $this->browseWithAudioFile(function (Browser $browser, string $uploadPath): void {
            $browser->script(<<<'JS'
                window.startedTransfers = 0;
                window.stoppedTransfers = 0;
                XMLHttpRequest.prototype.send = () => window.startedTransfers++;
                XMLHttpRequest.prototype.abort = () => window.stoppedTransfers++;
            JS);

            $browser->attach('#media-file', $uploadPath)
                ->waitUntil('window.startedTransfers === 1', 10)
                ->clickLink('Back to services')
                ->waitForDialog()
                ->assertDialogOpened('Upload in progress. Are you sure you want to leave?')
                ->dismissDialog()
                ->pause(1000)
                ->assertPathIs('/admin/services/upload-recording')
                ->assertVisible('@cancel-upload')
                ->assertScript('window.stoppedTransfers', 0)
                ->clickLink('Back to services')
                ->waitForDialog()
                ->acceptDialog()
                ->waitForLocation('/admin/services', 10)
                ->waitUntil('window.stoppedTransfers === 1', 5);
        });

        $this->assertSame(0, MediaProcessingLog::query()->count());
    }

    public function test_leaving_while_a_run_is_processing_closes_its_stream_without_asking(): void
    {
        $run = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Processing]);

        $this->browseWithAudioFile(function (Browser $browser) use ($run): void {
            $this->fakeProcessingUpdates($browser);
            $this->showRun($browser, $run);

            $browser->clickLink('Back to services')
                ->waitForLocation('/admin/services', 10)
                ->waitUntil('window.streams[0].readyState === 2', 5);
        });
    }

    public function test_a_service_in_parts_is_sent_together_and_put_in_order_before_anything_starts(): void
    {
        $this->browseWithAudioFile(function (Browser $browser): void {
            $browser->click('#wholeService')
                ->waitFor('#inParts', 10)
                ->click('#inParts')
                ->waitForText('Drop all the files here', 10)
                ->assertAttribute('#media-file', 'multiple', 'true');

            // One file is not a service in parts, and the page says so without sending it.
            $browser->script(<<<'JS'
                window.startedUploads = 0;
                window.addEventListener('livewire-upload-start', () => window.startedUploads++);
            JS);
            $this->chooseRecordings($browser, ['beginning.mp3']);
            $browser->waitForText('Only one file was chosen.', 10)
                ->assertScript('window.startedUploads', 0);

            $this->chooseRecordings($browser, ['end.mp3', 'beginning.mp3']);
            $browser->waitForText('The order is not certain', 20)
                ->assertDontSee('Only one file was chosen.')
                ->assertScript('window.startedUploads', 1)
                ->assertSeeIn('[data-recorded-part]:first-child', 'end.mp3')
                ->press('Join and process')
                ->waitForText('then tick this box', 10)
                ->click('[data-recorded-part]:first-child button[aria-label="Move end.mp3 later"]')
                ->waitForTextIn('[data-recorded-part]:first-child', 'beginning.mp3', 10)
                ->assertSeeIn('[data-recorded-part]:last-child', 'It is not known how much was missed here.')
                ->press('Choose other files')
                ->waitForText('Drop all the files here', 10)
                ->assertEnabled('#media-file');
        });

        $this->assertSame(0, MediaProcessingLog::query()->count());
    }

    /**
     * Chooses several recordings at once, as the browser's own file window does.
     *
     * @param  list<string>  $names
     */
    private function chooseRecordings(Browser $browser, array $names): void
    {
        $files = [];

        foreach ($names as $index => $name) {
            $path = sys_get_temp_dir().'/dusk-'.uniqid().'.mp3';

            try {
                $files[$name] = base64_encode((string) file_get_contents(RecordingFixture::audio($path, 2, 400 + 100 * $index)));
            } finally {
                @unlink($path);
            }
        }

        $browser->script(sprintf(<<<'JS'
            const chosen = new DataTransfer();
            Object.entries(%s).forEach(([name, content]) => chosen.items.add(
                new File([Uint8Array.from(atob(content), (character) => character.charCodeAt(0))], name, { type: 'audio/mpeg' })
            ));
            const input = document.querySelector('#media-file');
            input.files = chosen.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        JS, json_encode($files, JSON_THROW_ON_ERROR)));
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
     * Lists the body of every request the page makes to Livewire.
     */
    private function recordServerCalls(Browser $browser): void
    {
        $browser->script(<<<'JS'
            window.serverCalls = [];
            const sendToServer = window.fetch;
            window.fetch = (...request) => {
                window.serverCalls.push(String(request[1]?.body));

                return sendToServer(...request);
            };
        JS);
    }

    /**
     * Stands in for the server's stream, so that a test decides what arrives and when.
     */
    private function fakeProcessingUpdates(Browser $browser): void
    {
        $browser->script(<<<'JS'
            window.streams = [];
            window.EventSource = class extends EventTarget {
                static CLOSED = 2;
                readyState = 1;
                constructor(url) { super(); this.url = url; window.streams.push(this); }
                close() { this.readyState = 2; }
            };
            window.sendUpdate = (update) => window.streams.at(-1)
                .dispatchEvent(new MessageEvent('progress', { data: JSON.stringify(update) }));
        JS);
    }

    private function showRun(Browser $browser, MediaProcessingLog $run): void
    {
        $browser->script(<<<JS
            const root = document.querySelector('[x-data^="mediaUploadController"]').closest('[wire\\\\:id]');
            const wire = Livewire.find(root.getAttribute('wire:id'));
            wire.processingId = '{$run->processing_id}';
            wire.status = 'processing';
            wire.\$commit();
        JS);
        $browser->waitForText('Processing Status', 10)
            ->waitUntil("window.streams.at(-1)?.url === '/api/media/processing/{$run->processing_id}/stream'", 5);
    }

    private function limitInBytes(MediaType $type): int
    {
        return app(MediaValidationService::class)->maxFileSizeBytes($type);
    }

    /**
     * Makes the page see every file at this size, so that no test has to write a huge one.
     */
    private function reportEveryFileAs(Browser $browser, int $bytes): void
    {
        $browser->script("Object.defineProperty(File.prototype, 'size', { configurable: true, get: () => {$bytes} });");
    }

    /**
     * Lists what the page sends for an upload: "start" asks for an address, and "file" is the recording,
     * which is held back so that it can be seen in progress.
     */
    private function recordUploadRequests(Browser $browser): void
    {
        $browser->script(<<<'JS'
            window.uploadRequests = [];
            const send = window.fetch;
            window.fetch = (...request) => {
                if (String(request[1]?.body).includes('_startUpload')) {
                    window.uploadRequests.push('start');
                }

                return send(...request);
            };
            XMLHttpRequest.prototype.send = () => window.uploadRequests.push('file');
        JS);
    }

    private function giveFile(Browser $browser, string $way, string $path): void
    {
        if ($way === 'chosen') {
            $browser->attach('#media-file', $path);

            return;
        }

        $name = basename($path);
        $browser->script(<<<JS
            const files = new DataTransfer();
            files.items.add(new File(['audio-data'], '{$name}', { type: 'audio/mpeg' }));
            document.querySelector('#media-file').parentElement
                .dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: files }));
        JS);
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
