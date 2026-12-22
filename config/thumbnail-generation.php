<?php

return [
    'enabled' => env('THUMBNAIL_GENERATION_ENABLED', true),

    'storage' => [
        'disk' => env('THUMBNAIL_STORAGE_DISK', 'public'),
        'path' => env('THUMBNAIL_STORAGE_PATH', 'sermons/thumbnails'),
    ],

    'ffmpeg' => [
        'path' => env('FFMPEG_PATH', '/usr/bin/ffmpeg'),
        'probe_path' => env('FFPROBE_PATH', '/usr/bin/ffprobe'),
        'timeout' => env('THUMBNAIL_FFMPEG_TIMEOUT', 300),
        'threads' => env('THUMBNAIL_FFMPEG_THREADS', 2),
    ],

    'extraction' => [
        'start_offset' => env('THUMBNAIL_START_OFFSET', 300),
        'end_buffer' => env('THUMBNAIL_END_BUFFER', 60),
        'fallback_position' => env('THUMBNAIL_FALLBACK_POSITION', 0.5),
        'min_video_duration' => env('THUMBNAIL_MIN_DURATION', 420),
    ],

    'frame_review' => [
        // Opt in before sending video stills to OpenAI.
        'enabled' => env('THUMBNAIL_FRAME_REVIEW_ENABLED', false),
        'model' => env('THUMBNAIL_FRAME_REVIEW_MODEL', 'gpt-6-luna'),
    ],

    'processing' => [
        'memory_limit' => env('THUMBNAIL_MEMORY_LIMIT', '512M'),
        'temp_disk' => env('THUMBNAIL_TEMP_DISK', 'local'),
        'temp_path' => env('THUMBNAIL_TEMP_PATH', 'temp/thumbnails'),
        'cleanup_temp_files' => env('THUMBNAIL_CLEANUP_TEMP', true),
    ],

    'theme' => [
        'style' => env('THUMBNAIL_STYLE', 'centered'),
        'logo_path' => env('THUMBNAIL_LOGO_PATH', 'images/Primary.png'),
        'corner_overlay_path' => env('THUMBNAIL_CORNER_OVERLAY_PATH', 'images/brand/CBCBrandBottomCornerOverlay.png'),
        'palette' => [
            'background_color' => env('THUMBNAIL_BACKGROUND_COLOR', '#D7EAE6'),
            'foreground_color' => env('THUMBNAIL_FOREGROUND_COLOR', '#145557'),
        ],
    ],

];
