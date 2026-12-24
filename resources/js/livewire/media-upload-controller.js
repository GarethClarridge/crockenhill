const PROGRESS_THROTTLE_MS = 500; // 2 updates per second
const STALL_LIMIT_MS = 60 * 1000;
const ARRIVAL_LIMIT_MS = 15 * 60 * 1000; // Every byte is sent, and the server is still copying the file

const hasMediaFileDetail = (event, componentId) => {
    return event?.detail?.id === componentId && event?.detail?.property === 'mediaFile';
};

export const mediaUploadController = (config = {}) => {
    return {
        isDragOver: false,
        fileModifiedDate: null,
        componentId: config.componentId ?? null,
        maxFileSizeBytes: Number(config.maxFileSizeBytes ?? 0),
        lastProgressUpdate: 0,
        progressThrottleMs: PROGRESS_THROTTLE_MS,
        processingTriggered: false,
        uploadCancelled: false,
        uploadInProgress: false,
        uploadProgressValue: 0,
        uploadProblem: null,
        recordingFailure: false,
        stallLimitMs: STALL_LIMIT_MS,
        arrivalLimitMs: ARRIVAL_LIMIT_MS,
        stallTimer: null,
        currentFileName: null,
        listeners: [],
        stopWatchingRequests: [],

        init() {
            if (! this.componentId && this.$wire?.__instance?.id) {
                this.componentId = this.$wire.__instance.id;
            }

            this.registerUploadListeners();
            this.watchUploadRequests();
        },

        destroy() {
            this.stopWatchingForStall();
            this.removeUploadListeners();
            this.stopWatchingRequests.forEach((stopWatching) => stopWatching());
            this.stopWatchingRequests = [];
        },

        registerListener(eventName, handler) {
            window.addEventListener(eventName, handler);
            this.listeners.push({ eventName, handler });
        },

        removeUploadListeners() {
            this.listeners.forEach(({ eventName, handler }) => {
                window.removeEventListener(eventName, handler);
            });
            this.listeners = [];
        },

        setUploadProgressVisibility(isVisible) {
            const progress = this.$root.querySelector('[data-upload-progress]');

            if (progress) {
                progress.hidden = ! isVisible;
            }
        },

        updateUploadProgressDisplay(progress) {
            const progressBar = this.$root.querySelector('[data-upload-progress-bar]');
            const progressValue = this.$root.querySelector('[data-upload-progress-value]');

            if (progressBar) {
                progressBar.style.width = `${progress}%`;
                progressBar.setAttribute('aria-valuenow', String(progress));
            }

            if (progressValue) {
                progressValue.textContent = String(progress);
            }
        },

        /**
         * One file at a time. Livewire queues a second one behind the first, and a failed file stays at the
         * head of that queue until the server has answered. Changing the media type would restart this
         * controller, which would lose sight of an upload that is still going.
         */
        isPickerClosed() {
            return this.uploadInProgress || this.recordingFailure;
        },

        /**
         * Shown by the browser alone: Livewire gives no reason for the failure, and nothing has been
         * processed, so there is no processing error to record on the server.
         */
        showUploadFailure() {
            this.stopWatchingForStall();
            this.recordingFailure = false;
            this.processingTriggered = false;
            this.uploadInProgress = false;
            this.uploadProblem = 'failed';
            this.setUploadProgressVisibility(false);
        },

        /**
         * Tells the person when nothing has moved for a while. It never stops the upload: the file cannot be
         * resumed, and a slow connection may still recover, so that choice is left to them.
         */
        watchForStall() {
            this.stopWatchingForStall();

            const limitMs = this.uploadProgressValue >= 100 ? this.arrivalLimitMs : this.stallLimitMs;

            this.stallTimer = window.setTimeout(() => {
                this.uploadProblem = 'stalled';
            }, limitMs);
        },

        stopWatchingForStall() {
            window.clearTimeout(this.stallTimer);
            this.stallTimer = null;
        },

        /**
         * Livewire's progress event names neither its component nor its property, unlike its other upload
         * events, so it is matched by the input that sent it.
         */
        isOwnProgress(event) {
            return this.uploadInProgress && event.target === this.$root.querySelector('#media-file');
        },

        /**
         * Livewire asks the server to record each step of an upload, a failure included, and tells the page
         * nothing until the server has answered. When the connection is lost that request fails as well, so
         * the page watches the requests themselves.
         */
        watchUploadRequests() {
            this.stopWatchingRequests = ['_startUpload', '_finishUpload', '_uploadErrored'].map((step) => {
                return this.$wire.$intercept(step, ({ action, onError, onFailure }) => {
                    if (action.params[0] !== 'mediaFile') {
                        return;
                    }

                    if (step === '_uploadErrored') {
                        this.showUploadFailure();
                        this.recordingFailure = true;
                    }

                    onError(() => this.abandonUpload());
                    onFailure(() => this.abandonUpload());
                });
            });
        },

        abandonUpload() {
            if (this.uploadCancelled) {
                return;
            }

            this.showUploadFailure();
            // Livewire still holds the file at the head of its queue, where it would keep the next one from starting.
            this.$wire.$cancelUpload('mediaFile');
        },

        registerUploadListeners() {
            this.registerListener('livewire-upload-start', (event) => {
                if (! hasMediaFileDetail(event, this.componentId)) {
                    return;
                }

                this.processingTriggered = false;
                this.uploadCancelled = false;
                this.uploadProblem = null;
                this.uploadInProgress = true;
                this.uploadProgressValue = 0;
                this.setUploadProgressVisibility(true);
                this.updateUploadProgressDisplay(0);
                this.watchForStall();
            });

            this.registerListener('livewire-upload-progress', (event) => {
                if (! this.isOwnProgress(event)) {
                    return;
                }

                this.uploadProblem = null;
                this.uploadProgressValue = Math.round(event.detail.progress);
                this.updateUploadProgressDisplay(this.uploadProgressValue);
                this.watchForStall();

                if (this.$wire.status !== 'uploading') {
                    return;
                }

                const now = Date.now();

                if (now - this.lastProgressUpdate < this.progressThrottleMs) {
                    return;
                }

                this.lastProgressUpdate = now;
                this.$wire.call('updateUploadProgress', this.uploadProgressValue);
            });

            this.registerListener('livewire-upload-finish', (event) => {
                if (! hasMediaFileDetail(event, this.componentId)) {
                    return;
                }

                if (this.uploadCancelled || this.processingTriggered) {
                    return;
                }

                this.stopWatchingForStall();
                this.processingTriggered = true;
                this.uploadInProgress = false;
                this.uploadProblem = null;
                this.setUploadProgressVisibility(false);
                this.$wire.call('uploadComplete');
            });

            this.registerListener('livewire-upload-error', (event) => {
                if (! hasMediaFileDetail(event, this.componentId)) {
                    return;
                }

                this.showUploadFailure();
            });

            this.registerListener('beforeunload', (event) => {
                if (! this.uploadInProgress) {
                    return;
                }

                event.preventDefault();
                event.returnValue = 'Upload in progress. Are you sure you want to leave?';

                return event.returnValue;
            });
        },

        /**
         * Livewire starts sending as soon as its own `change` listener on the input runs, so this one sits on
         * an element around the input and runs first, in the capture phase. Stopping the event there means
         * that Livewire never learns of the file. Dropped files come this way too.
         */
        refuseOversizedFile(event) {
            const file = event.target.files?.[0];

            if (! file || this.maxFileSizeBytes <= 0 || file.size <= this.maxFileSizeBytes) {
                return;
            }

            event.stopPropagation();
            event.target.value = '';
            this.currentFileName = file.name;
            this.uploadProblem = 'oversized';
        },

        handleFileInputChange(event) {
            const file = event.target?.files?.[0];

            if (! file) {
                return;
            }

            const modifiedDate = new Date(file.lastModified);
            this.currentFileName = file.name;
            const fileName = this.$root.querySelector('[data-upload-file-name]');

            if (fileName) {
                fileName.textContent = file.name;
            }
            this.fileModifiedDate = modifiedDate.toISOString().split('T')[0];
            this.$wire.set('fileModifiedDate', this.fileModifiedDate);
        },

        cancelUpload() {
            this.stopWatchingForStall();
            this.uploadCancelled = true;
            this.processingTriggered = false;
            this.uploadInProgress = false;
            this.uploadProblem = null;
            this.setUploadProgressVisibility(false);
            this.$wire.$cancelUpload('mediaFile', () => {
                this.$wire.call('cancelUpload');
            });
        },

        handleDrop(event) {
            const file = event.dataTransfer?.files?.[0];

            if (! file || this.isPickerClosed()) {
                return;
            }

            // From here a dropped file is a chosen one: Livewire sends its upload events only for the input.
            const input = this.$root.querySelector('#media-file');
            input.files = event.dataTransfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        },

    };
};

window.mediaUploadController = mediaUploadController;
