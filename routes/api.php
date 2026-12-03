<?php

use App\Http\Controllers\Api\ChurchServiceController;
use App\Http\Controllers\Api\MailgunInboundWebhookController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\NoticesCalendarController;
use App\Http\Controllers\Api\SermonApiController;
use App\Http\Middleware\RedirectAbsorbedSermon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Authentication route
Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Upcoming meeting dates for the projector notices player (read-only, public)
Route::get('notices/calendar', NoticesCalendarController::class)
    ->middleware('throttle:api')
    ->name('api.notices.calendar');

// Sermon data endpoints (read-only)
Route::prefix('sermons')->name('api.sermons.')->group(function () {
    Route::get('/', [SermonApiController::class, 'index'])
        ->middleware('throttle:api')
        ->name('index');

    Route::get('{sermon}', [SermonApiController::class, 'show'])
        ->middleware(['throttle:api', RedirectAbsorbedSermon::class])
        ->name('show');
});

Route::prefix('services')
    ->name('api.services.')
    ->middleware([
        'auth:sanctum',
        'service.access',
    ])
    ->group(function () {
        Route::post('openlp', [ChurchServiceController::class, 'store'])
            ->middleware('throttle:media-upload')
            ->name('openlp.store');

        Route::get('next', [ChurchServiceController::class, 'next'])
            ->middleware('throttle:api')
            ->name('next');

        Route::get('{churchService}', [ChurchServiceController::class, 'show'])
            ->middleware('throttle:api')
            ->name('show');
    });

Route::post('webhooks/mailgun/inbound', MailgunInboundWebhookController::class)
    ->middleware([
        'service-tracking.enabled',
        'throttle:mailgun-probe',
        'mailgun.signature',
        'throttle:mailgun-inbound',
    ])
    ->name('api.webhooks.mailgun.inbound');

// Unified media processing endpoints
Route::prefix('media')->name('api.media.')->group(function () {
    // Upload endpoints for each type
    Route::post('{type}', [MediaController::class, 'upload'])
        ->where('type', 'audio|video|livestream')
        ->middleware([
            'auth:sanctum',
            'media.process',
            'import-ingress',
            'throttle:media-upload',
        ])
        ->name('upload');
});

// Processing management routes
Route::middleware(['auth:sanctum', 'media.process'])
    ->name('api.media.processing.')
    ->group(function () {
        Route::get('media/processing/{processingId}/status', [MediaController::class, 'status'])
            ->middleware('throttle:api')
            ->name('status');

        Route::get('media/processing/{processingId}/stream', [MediaController::class, 'stream'])
            ->middleware('throttle:processing-stream')
            ->name('stream');

        Route::delete('media/processing/{processingId}', [MediaController::class, 'cancel'])
            ->middleware('throttle:api')
            ->name('cancel');

        /**
         * A retry re-enters the pipeline, so it admits new work in exactly the
         * sense §15.2 blocks. Status, stream and cancel stay open: they observe
         * or stop work, and cancelling during a window is something an operator
         * may legitimately need to do.
         */
        Route::post('media/processing/{processingId}/retry', [MediaController::class, 'retry'])
            ->middleware(['import-ingress', 'throttle:media-retry'])
            ->name('retry');

        Route::post('media/processing/{processingId}/confirm-segment', [MediaController::class, 'confirmSegment'])
            ->middleware('throttle:api')
            ->name('confirm-segment');
    });
