<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

/**
 * The one question a held song asks its reviewer, in place of a bare "Approve for publication"
 * (operator, 17 December, on 692: "I don't understand what I'm supposed to do with this
 * interface"). Every question is asked so that Yes publishes the clip (operator, 17 December: an
 * answer "No, it's silence: publish it" read backwards); No opens its timing, or withholds it where moving an edge
 * cannot help. Several doubts are one question listing each check, so the clip is never asked two
 * questions that could be answered inconsistently (operator, 10-06).
 *
 * @phpstan-type Answer array{label: string, action: 'timing'|'reject'}
 * @phpstan-type Question array{question: string, checks: list<string>, yes: string, no: Answer}
 */
final class SongCheckQuestion
{
    /**
     * Each doubt: its own question, the check it lists among others, and what No does.
     *
     * @var array<string, array{question: string, check: string, no: string, action: 'timing'|'reject', yes?: string}>
     */
    private const DOUBTS = [
        'song_possible_quiet_introduction' => ['question' => 'Is it silent before the singing starts?',
            'check' => 'It is silent before the singing starts.', 'yes' => 'Yes, it’s silent: publish it',
            'no' => 'No, there’s music: set the start earlier', 'action' => 'timing'],
        'song_musical_introduction_moved' => ['question' => 'Does the clip start with this song’s introduction, and nothing else?',
            'check' => 'It starts with this song’s introduction, and nothing else.', 'no' => 'No, set the start', 'action' => 'timing'],
        'song_opening_missing' => ['question' => 'Does the clip start at the song’s first sung line?',
            'check' => 'It starts at the song’s first sung line.', 'no' => 'No, set the start', 'action' => 'timing'],
        'song_boundary_trailing_content' => ['question' => 'Does the clip end when the song ends?',
            'check' => 'It ends when the song ends.', 'no' => 'No, set the end', 'action' => 'timing'],
        'song_cut_while_singing' => ['question' => 'Does the clip end when the song ends?',
            'check' => 'It ends when the song ends.', 'no' => 'No, set the end', 'action' => 'timing'],
        'song_closing_missing' => ['question' => 'Does the clip end when the song ends?',
            'check' => 'It ends when the song ends.', 'no' => 'No, set the end', 'action' => 'timing'],
        'song_lyrics_outside_section' => ['question' => 'Is all of the singing inside the clip?',
            'check' => 'All of the singing is inside the clip.', 'no' => 'No, adjust it', 'action' => 'timing'],
        'short_song_clip' => ['question' => 'Is the whole song in the clip?',
            'check' => 'The whole song is in the clip.', 'no' => 'No, adjust it', 'action' => 'timing'],
        'uncorroborated_partial_recording' => ['question' => 'Is the whole song in the clip?',
            'check' => 'The whole song is in the clip.', 'no' => 'No, adjust it', 'action' => 'timing'],
        'unresolved_multiple_songs' => ['question' => 'Is the clip one whole song?',
            'check' => 'It is one whole song.', 'no' => 'No, adjust it', 'action' => 'timing'],
        'adjacent_same_song' => ['question' => 'Is the clip one whole song?',
            'check' => 'It is one whole song.', 'no' => 'No, adjust it', 'action' => 'timing'],
        'song_section_without_song' => ['question' => 'Is the clip a song?',
            'check' => 'It is a song.', 'no' => 'No, don’t publish it', 'action' => 'reject'],
        'song_section_without_music' => ['question' => 'Is the clip a song?',
            'check' => 'It is a song.', 'no' => 'No, don’t publish it', 'action' => 'reject'],
        'song_speech_under_loop' => ['question' => 'Is the clip a song?',
            'check' => 'It is a song.', 'no' => 'No, don’t publish it', 'action' => 'reject'],
        'song_loudness_missed' => ['question' => 'Does the clip sound all right?',
            'check' => 'It sounds all right.', 'no' => 'No, don’t publish it', 'action' => 'reject'],
        'song_sound_untreated' => ['question' => 'Does the clip sound all right?',
            'check' => 'It sounds all right.', 'no' => 'No, don’t publish it', 'action' => 'reject'],
    ];

    /**
     * The question for a held song's review reason kinds; null when none is known, where the page
     * offers publishing without a question.
     *
     * @param  list<string>  $kinds
     * @return Question|null
     */
    public static function for(array $kinds): ?array
    {
        $doubts = array_values(array_intersect_key(self::DOUBTS, array_flip($kinds)));
        $questions = array_values(array_unique(array_column($doubts, 'question')));

        if ($doubts === []) {
            return null;
        }

        if (count($questions) === 1) {
            $doubt = $doubts[0];

            return ['question' => $doubt['question'], 'checks' => [], 'yes' => $doubt['yes'] ?? 'Yes, publish it',
                'no' => ['label' => $doubt['no'], 'action' => $doubt['action']]];
        }

        $timing = in_array('timing', array_column($doubts, 'action'), true);

        return ['question' => 'Is the clip right?', 'checks' => array_values(array_unique(array_column($doubts, 'check'))), 'yes' => 'Yes, publish it',
            'no' => $timing ? ['label' => 'No, adjust it', 'action' => 'timing'] : ['label' => 'No, don’t publish it', 'action' => 'reject']];
    }
}
