<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Bible Passages
    |--------------------------------------------------------------------------
    |
    | Members can search the song catalogue by Bible passage. Passages added by
    | hand always count. Suggested passages stay hidden from members until the
    | maintainer has checked a sample and sets `show_suggestions`; only those at
    | or above `minimum_confidence` are then shown.
    |
    */

    'scripture' => [
        'enabled' => env('SONG_SCRIPTURE_ENABLED', true),
        'show_suggestions' => env('SONG_SCRIPTURE_SHOW_SUGGESTIONS', false),
        'minimum_confidence' => (float) env('SONG_SCRIPTURE_MINIMUM_CONFIDENCE', 0.8),

        // `songs:suggest-scripture` is run by hand and makes paid calls. It refuses to run until enabled.
        'suggester' => [
            'enabled' => env('SONG_SCRIPTURE_SUGGESTER_ENABLED', false),
            'model' => env('SONG_SCRIPTURE_MODEL', 'gpt-5.6-luna'),
            'reasoning_effort' => env('SONG_SCRIPTURE_REASONING_EFFORT', 'low'),
            'max_completion_tokens' => (int) env('SONG_SCRIPTURE_MAX_COMPLETION_TOKENS', 6000),
            'max_per_song' => 5,
        ],
    ],

];
