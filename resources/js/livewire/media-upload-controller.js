const STALL_LIMIT_MS = 60 * 1000;
const ARRIVAL_LIMIT_MS = 15 * 60 * 1000; // Every byte is sent, and the server is still copying the file
const REFUSED_STREAM_RETRY_MS = 30 * 1000;
const FINISHED_STATUSES = ['completed', 'failed', 'cancelled', 'manual_review'];
const LEAVING_QUESTION = 'Upload in progress. Are you sure you want to leave?';

const hasMediaFileDetail = (event, componentId) => {
    return event?.detail?.id === componentId && event?.detail?.property === 'mediaFile';
};

/**
 * The only owner of what the browser knows about an upload: the progress bar, cancelling the transfer, and the
 * live processing updates. Livewire keeps the rest: checking the file, the processing ID and the run's status.
 */
export const mediaUploadController = (config = {}) => {
    return {
        isDragOver: false,
        fileModifiedDate: null,
        componentId: config.componentId ?? null,
        maxFileSizeBytes: Number(config.maxFileSizeBytes ?? 0),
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
        stopTransfer: null,
        followedProcessingId: null,
        processingUpdates: null,
        refusedStreamTimer: null,
        lastUpdateShown: null,
        waitingUpdate: null,
        showingUpdate: false,

        init() {
            if (! this.componentId && this.$wire?.__instance?.id) {
                this.componentId = this.$wire.__instance.id;
            }

            // Kept, because Livewire has already let go of the component by the time destroy() runs.
            this.stopTransfer = this.$wire.$cancelUpload;

            this.registerUploadListeners();
            this.watchUploadRequests();
        },

        destroy() {
            this.stopFollowingProcessing();

            if (this.uploadInProgress) {
                this.stopTransfer('mediaFile');
            }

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
                this.watchForStall();
            });

            this.registerListener('livewire-upload-progress', (event) => {
                if (! this.isOwnProgress(event)) {
                    return;
                }

                this.uploadProblem = null;
                this.uploadProgressValue = Math.round(event.detail.progress);
                this.watchForStall();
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
                event.returnValue = LEAVING_QUESTION;

                return event.returnValue;
            });

            // Links inside the site change the page without unloading it, so the browser does not ask.
            this.registerListener('livewire:navigate', (event) => {
                if (this.uploadInProgress && ! window.confirm(LEAVING_QUESTION)) {
                    event.preventDefault();
                }
            });
        },

        /**
         * Livewire starts sending as soon as its own `change` listener on the input runs, so this one sits on
         * an element around the input and runs first, in the capture phase. Stopping the event there means
         * that Livewire never learns of the file. Dropped files come this way too.
         */
        refuseUnusableChoice(event) {
            const files = this.chosenFiles(event.target);
            const bytes = files.reduce((total, file) => total + file.size, 0);
            const isOversized = this.maxFileSizeBytes > 0 && bytes > this.maxFileSizeBytes;
            const isOnlyPart = event.target.multiple && files.length === 1;

            if (files.length === 0 || (! isOversized && ! isOnlyPart)) {
                return;
            }

            this.currentFileName = this.describeFiles(files);
            this.uploadProblem = isOversized ? 'oversized' : 'one-part';
            event.stopPropagation();
            event.target.value = '';
        },

        /**
         * A service recorded in parts is chosen together and sent as one upload. Otherwise only the first counts.
         */
        chosenFiles(input) {
            const files = Array.from(input?.files ?? []);

            return input?.multiple ? files : files.slice(0, 1);
        },

        describeFiles(files) {
            return files.length === 1 ? files[0].name : `${files.length} files`;
        },

        handleFileInputChange(event) {
            const files = this.chosenFiles(event.target);

            if (files.length === 0) {
                return;
            }

            const modifiedDate = new Date(Math.min(...files.map((file) => file.lastModified)));
            this.currentFileName = this.describeFiles(files);
            this.fileModifiedDate = modifiedDate.toISOString().split('T')[0];
            this.$wire.set('fileModifiedDate', this.fileModifiedDate);
        },

        cancelUpload() {
            this.stopWatchingForStall();
            this.uploadCancelled = true;
            this.processingTriggered = false;
            this.uploadInProgress = false;
            this.uploadProblem = null;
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

        /**
         * Runs whenever Livewire's processing ID or status changes, so there is one stream for each run and none
         * once the run has ended, been cancelled or been put aside for another upload.
         */
        followProcessing(processingId, status) {
            if (! processingId || FINISHED_STATUSES.includes(status)) {
                this.stopFollowingProcessing();

                return;
            }

            if (processingId === this.followedProcessingId) {
                return;
            }

            this.stopFollowingProcessing();
            this.followedProcessingId = processingId;
            this.openProcessingUpdates();
        },

        openProcessingUpdates() {
            const updates = new EventSource(`/api/media/processing/${this.followedProcessingId}/stream`);
            this.processingUpdates = updates;

            updates.addEventListener('progress', (event) => this.receiveProcessingUpdate(event.data));

            // The browser reopens a dropped connection itself. It gives up only when the server refuses, as it
            // does for a moment during a deployment.
            updates.onerror = () => {
                if (updates.readyState !== EventSource.CLOSED) {
                    return;
                }

                this.closeProcessingUpdates();
                this.refusedStreamTimer = window.setTimeout(() => this.openProcessingUpdates(), REFUSED_STREAM_RETRY_MS);
            };
        },

        closeProcessingUpdates() {
            window.clearTimeout(this.refusedStreamTimer);
            this.processingUpdates?.close();
            this.processingUpdates = null;
        },

        stopFollowingProcessing() {
            this.closeProcessingUpdates();
            this.followedProcessingId = null;
            this.lastUpdateShown = null;
            this.waitingUpdate = null;
        },

        receiveProcessingUpdate(data) {
            let update;

            try {
                update = JSON.parse(data);
            } catch {
                return; // The marker that ends each stream. The browser opens another if the run is not over.
            }

            this.waitingUpdate = { status: update.status, step: update.current_step, progress: update.progress_percentage };
            this.showWaitingUpdate();
        },

        /**
         * One request at a time. Updates that arrive meanwhile replace each other, so a burst costs one more.
         */
        async showWaitingUpdate() {
            if (this.showingUpdate) {
                return;
            }

            this.showingUpdate = true;

            while (this.waitingUpdate) {
                const update = this.waitingUpdate;
                const processingId = this.followedProcessingId;
                const fingerprint = JSON.stringify(update);
                this.waitingUpdate = null;

                if (fingerprint === this.lastUpdateShown) {
                    continue;
                }

                try {
                    await this.$wire.checkProcessingStatus();
                } catch {
                    continue; // Not marked as shown, so the next stream shows it.
                }

                if (processingId !== this.followedProcessingId) {
                    continue;
                }

                this.lastUpdateShown = fingerprint;

                if (FINISHED_STATUSES.includes(update.status)) {
                    this.closeProcessingUpdates();
                }
            }

            this.showingUpdate = false;
        },
    };
};

window.mediaUploadController = mediaUploadController;
