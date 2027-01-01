<div
    x-data="mediaUploadController({
        componentId: @js($this->getId()),
        maxFileSizeBytes: @js($maxFileSizeBytes ?? 0)
    })"
    x-effect="followProcessing($wire.processingId, $wire.status)"
>
    <x-admin.form-shell title="Upload recording" description="Audio, sermon video, or full livestream — processing starts automatically.">
        <x-slot:actions>
            <x-button link="{{ route('admin.services.index') }}" variant="outline" inline>
                Back to services
            </x-button>
        </x-slot:actions>

        {{-- §15.2 import window: the API refuses uploads with a 503, and this screen calls the
             processor directly, so the operator is told before choosing a file rather than after
             submitting one. An explanation replaces the form; greyed-out controls that cannot be
             used would say less. --}}
        @if($this->importIngressBlocked)
            <x-alert type="warning" title="Uploads are paused for a scheduled archive import">
                @if($importIngressRefused)
                    <p class="font-semibold">Your recording was not accepted.</p>
                @endif
                <p @class(['mt-2' => $importIngressRefused])>
                    New recordings are not being accepted while the import window is open. Keep your file —
                    nothing has been lost — and upload it once the window closes.
                </p>
                @if($this->importIngressOperation)
                    <p class="mt-2">
                        Import operation: <span class="font-mono">{{ $this->importIngressOperation }}</span>
                    </p>
                @endif
                <p class="mt-2">
                    Order-of-service emails arriving now are still being stored and will process automatically
                    when the window closes.
                </p>
            </x-alert>
        @endif

        {{-- Upload Form --}}
        @if(
            ! $this->importIngressBlocked
            && (
                in_array($status, [\App\Enums\UploadState::Idle, \App\Enums\UploadState::Uploading], true)
                || ($status === \App\Enums\UploadState::Failed && $processingId === null && $tempFilePath === null)
            )
        )
            @if($contextChurchService)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-cbc-teal/30 bg-cbc-teal/5 px-4 py-3">
                    <p class="text-sm text-gray-700">
                        Uploading for <strong>{{ $contextChurchService->date->format('j F Y') }} — {{ $contextChurchService->service->label() }}</strong>
                    </p>
                    <x-button link="{{ route('admin.services.upload-recording') }}" variant="outline" size="sm" inline>
                        Wrong service?
                    </x-button>
                </div>
            @endif

            <x-card heading="Recording">
                <div class="space-y-6">
                    {{-- Media Type Selection --}}
                    <div>
                        <x-select
                            label="Media type"
                            required
                            wire:model.live="mediaType"
                            x-bind:disabled="isPickerClosed()"
                            placeholder="Select media type..."
                            :options="[
                                ['id' => 'audio', 'name' => 'Audio only'],
                                ['id' => 'video', 'name' => 'Sermon video'],
                                ['id' => 'livestream', 'name' => 'Full livestream'],
                            ]"
                        />

                        {{-- Dynamic descriptions based on selection --}}
                        <div class="mt-2 text-sm text-gray-600">
                            @if($mediaType === 'audio')
                                <p><strong>Audio:</strong> Direct sermon recording → Transcription → AI Analysis → Sermon Record</p>
                            @elseif($mediaType === 'video')
                                <p><strong>Video:</strong> Pre-edited sermon video → Audio Extraction → Transcription → AI Analysis → Sermon Record</p>
                            @elseif($mediaType === 'livestream')
                                <p><strong>Livestream:</strong> Full service recording → Segmentation → Audio Extraction → Transcription → AI Analysis → Sermon Record</p>
                            @endif
                        </div>
                    </div>

                    {{-- Service Selection: defaults per media type (livestream → morning,
                         video/audio → evening) and overrides automatic detection. --}}
                    @if($mediaType && ! $contextChurchService)
                        <div>
                            <x-select
                                label="Service"
                                required
                                wire:model.live="serviceOverride"
                                :options="[
                                    ['id' => 'morning', 'name' => 'Morning'],
                                    ['id' => 'evening', 'name' => 'Evening'],
                                ]"
                            />
                            <p class="mt-2 text-sm text-gray-600">Which service this recording is for. We pre-select based on the media type — change it if it's wrong.</p>
                            @error('serviceOverride')
                                <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    @if($mediaType === 'video' && config('media-processing.video_auto_trim.enabled', true))
                        <div class="rounded-lg border border-gray-200 bg-gray-50 p-4">
                            <x-toggle
                                label="Auto-trim to sermon"
                                hint="Use this for roughly clipped sermon videos with a short song, prayer, or notices at the start or end. Leave it off for already-clean sermon clips. Ambiguous runs may pause for manual review."
                                wire:model.live="autoTrimVideo" />

                            <div class="mt-3 text-sm text-gray-600">
                                @if($autoTrimVideo)
                                    <p><strong>Auto-trim:</strong> Segment recording → Classify sermon bounds → Extract trimmed sermon video → Transcription → AI Analysis</p>
                                    <p class="mt-1">Choose <strong>Full livestream</strong> instead when you are uploading the entire service and want the full livestream workflow.</p>
                                @else
                                    <p><strong>Whole sermon video:</strong> Upload the video as-is when it already starts and ends in the right place.</p>
                                @endif
                            </div>
                        </div>
                    @endif

                    @if($mediaType === 'audio')
                        <div class="rounded-lg border border-gray-200 bg-gray-50 p-4">
                            <x-toggle
                                label="Whole service"
                                hint="Turn this on when the recording is the whole service, not just the sermon: for example a week the camera failed, or an old cassette. Songs, readings and other talks are found and cut, and the sermon is cut on the preacher's own words."
                                x-bind:disabled="$wire.inParts && isPickerClosed()"
                                wire:model.live="wholeService" />

                            <div class="mt-3 text-sm text-gray-600">
                                @if($wholeService)
                                    <p><strong>Whole service:</strong> Transcribe the service → Find its parts → Cut the sermon, talks and songs as MP3s → AI Analysis</p>
                                @else
                                    <p><strong>Sermon only:</strong> Upload the recording as-is when it is the sermon alone.</p>
                                @endif
                            </div>
                        </div>
                    @endif

                    @if($this->offersParts)
                        <div class="rounded-lg border border-gray-200 bg-gray-50 p-4">
                            <x-toggle
                                label="Recorded in parts"
                                hint="Turn this on when the camera or recorder stopped and started again, so the service is in more than one file. Choose all the files together. They are joined and processed as one service."
                                x-bind:disabled="isPickerClosed()"
                                wire:model.live="inParts" />
                        </div>
                    @endif

                    {{-- File Upload Area --}}
                    @if($mediaType)
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2" for="media-file">
                                @if($inParts)
                                    Upload every part of the service <span class="text-red-500">*</span>
                                @elseif($mediaType === 'audio')
                                    Upload sermon audio file <span class="text-red-500">*</span>
                                @elseif($mediaType === 'video')
                                    Upload sermon video file <span class="text-red-500">*</span>
                                @elseif($mediaType === 'livestream')
                                    Upload full livestream file <span class="text-red-500">*</span>
                                @else
                                    Upload media file <span class="text-red-500">*</span>
                                @endif
                            </label>

                            {{-- The upload controller shows this without asking the server, which may be the thing that cannot be reached. --}}
                            <x-alert type="error" title="Your recording was not uploaded." class="mb-4" x-show="uploadProblem === 'failed'" x-cloak>
                                <p class="mt-1">
                                    The connection was lost, or the website refused the file. Nothing has been processed, and the file is still on your computer.
                                </p>
                                <p class="mt-1">
                                    Check your internet connection, then choose the file again. If the same file fails twice, it may be too big for the website.
                                </p>
                            </x-alert>

                            <x-alert type="error" title="The upload has stopped." class="mb-4" x-show="uploadProblem === 'stalled'" x-cloak>
                                <p class="mt-1">
                                    The upload is no longer moving. Check your internet connection and wait a moment.
                                </p>
                                <p class="mt-1">
                                    If the bar does not start moving again, press Cancel and choose the file again.
                                </p>
                            </x-alert>

                            <x-alert type="error" title="Your recording is too big." class="mb-4" x-show="uploadProblem === 'oversized'" x-cloak>
                                <p class="mt-1">
                                    @if($inParts)
                                        Together, the parts are over the limit of {{ $maxFileSize ?? 'N/A' }}, so none of them was uploaded.
                                    @else
                                        <span class="break-all font-medium" data-oversized-file x-text="currentFileName"></span> is over the limit of {{ $maxFileSize ?? 'N/A' }}, so none of it was uploaded.
                                    @endif
                                </p>
                                <p class="mt-1">
                                    {{ $inParts ? 'Choose smaller files' : 'Choose a smaller file' }}, or check that you have picked the right media type.
                                </p>
                            </x-alert>

                            @if($inParts)
                                <x-alert type="error" title="Only one file was chosen." class="mb-4" x-show="uploadProblem === 'one-part'" x-cloak>
                                    <p class="mt-1">
                                        Choose every part of the service at the same time. If it is all in one file, turn off “Recorded in parts”.
                                    </p>
                                </x-alert>
                            @endif

                            {{-- Drag and Drop Area --}}
                            <div
                                x-on:change.capture="refuseUnusableChoice($event)"
                                x-on:dragover.prevent="isDragOver = true"
                                x-on:dragleave.prevent="isDragOver = false"
                                x-on:drop.prevent="isDragOver = false; handleDrop($event)"
                                x-bind:class="{
                                    'border-cbc-teal bg-cbc-teal/5': isDragOver,
                                    'border-gray-300': !isDragOver
                                }"
                                class="border-2 border-dashed rounded-lg p-8 text-center hover:border-gray-400 transition-colors duration-200"
                            >
                                {{-- Follows the controller, not wire:loading: that ends only when the server has answered, so a lost connection left it showing for ever. --}}
                                <div x-show="! uploadInProgress">
                                    <svg class="mx-auto h-12 w-12 text-gray-400 mb-4" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                        <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>

                                    @if($mediaFile)
                                        <p id="media-file-selected" class="text-sm text-gray-600 mb-2">File selected: <strong>{{ collect(\Illuminate\Support\Arr::wrap($mediaFile))->map->getClientOriginalName()->join(', ') }}</strong></p>
                                        <p id="media-file-ready" class="text-sm text-gray-500">Ready to upload</p>
                                    @else
                                        <p class="text-lg text-gray-600 mb-2">{{ $inParts ? 'Drop all the files here or click to browse' : 'Drop your file here or click to browse' }}</p>
                                        <p id="media-file-size" class="text-sm text-gray-500">{{ $inParts ? 'Maximum size of all the files together' : 'Maximum file size' }}: {{ $maxFileSize ?? 'N/A' }}</p>
                                        <p id="media-file-formats" class="text-sm text-gray-500">Accepted formats: {{ $allowedExtensions ?? 'N/A' }}</p>
                                    @endif
                                </div>

                                <div x-show="uploadInProgress" x-cloak class="inline-block align-middle mt-4 mr-4">
                                    <span class="text-cbc-teal inline-flex items-center py-2">
                                        <svg class="animate-spin h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                        </svg>
                                        <span class="text-sm leading-none">Uploading...</span>
                                    </span>
                                </div>

                                <input
                                    wire:key="media-file-{{ $inParts ? 'parts' : 'whole' }}"
                                    wire:model="mediaFile"
                                    type="file"
                                    @if($inParts) multiple @endif
                                    id="media-file"
                                    class="sr-only"
                                    accept="{{ $acceptAttribute }}"
                                    aria-describedby="{{ $mediaFile ? 'media-file-selected media-file-ready' : 'media-file-size media-file-formats' }}{{ $errors->has('mediaFile') ? ' media-file-error' : '' }}"
                                    @error('mediaFile') aria-invalid="true" @enderror
                                    x-bind:disabled="isPickerClosed()"
                                    x-on:change="handleFileInputChange($event)"
                                />
                                <input type="hidden" x-model="fileModifiedDate" />
                                <label for="media-file" class="cursor-pointer inline-block align-middle" x-bind:class="{ 'pointer-events-none opacity-50': isPickerClosed() }">
                                    <span class="mt-4 inline-flex items-center rounded-md bg-cbc-teal px-4 py-2 text-white transition-colors duration-200 hover:bg-cbc-teal-dark focus-within:ring-2 focus-within:ring-cbc-teal focus-within:ring-offset-2">
                                        {{ $inParts ? 'Choose files' : 'Choose file' }}
                                    </span>
                                </label>
                            </div>

                            @error('mediaFile')
                                <p id="media-file-error" class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>
                            @enderror
                            @error('mediaFile.*')
                                <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        @include('livewire.media-upload.progress')

                        <p class="text-sm text-gray-500">
                            @if($inParts)
                                You check the order of the parts after the upload finishes. Nothing is processed before then.
                            @else
                                Processing starts automatically after the upload finishes.
                            @endif
                        </p>
                    @endif
                </div>
            </x-card>
        @endif

        @if($parts !== null && ! $this->importIngressBlocked)
            @include('livewire.media-upload.order')
        @endif

        @if($status === \App\Enums\UploadState::AlreadyProcessed && ! $this->importIngressBlocked)
            @include('livewire.media-upload.already-processed')
        @endif

        {{-- Processing Status --}}
        @if(! in_array($status, [\App\Enums\UploadState::Idle, \App\Enums\UploadState::Uploading, \App\Enums\UploadState::CheckingParts, \App\Enums\UploadState::AlreadyProcessed], true))
            @include('livewire.media-upload.status')
        @endif

        <x-slot:sidebar>
            <x-card heading="Upload notes">
                <div class="space-y-3 text-sm text-gray-600">
                    <p><strong>Audio only</strong> for a clean sermon recording, <strong>Sermon video</strong> for a pre-edited clip, <strong>Full livestream</strong> for the whole service.</p>
                    <p>Livestream filenames like <code class="rounded bg-gray-100 px-1">2026-02-22 AM.mp4</code> let the pipeline match the recording to its service automatically.</p>
                    <p>If a file has been processed before, you are asked before it is processed again. Most older recordings can't be recognised this way.</p>
                    <p>If the camera or recorder stopped during the service, turn on <strong>Recorded in parts</strong> and choose all the files together. It is offered for a full livestream and for whole-service audio.</p>
                    <p>You can leave this page once the upload finishes — processing continues in the background and progress is shown on the service page.</p>
                </div>
            </x-card>
        </x-slot:sidebar>
    </x-admin.form-shell>
</div>
