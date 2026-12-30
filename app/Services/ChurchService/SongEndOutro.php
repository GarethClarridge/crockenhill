<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Services\ChurchService\OutputEdges\EdgeReason;

/**
 * @phpstan-import-type Ownership from SongEndSpokenWords
 *
 * How a song that runs into speech ends, from its separated voice and instruments (RA3e, video plan
 * §4.1d, E29; operator 11-08):
 *
 * - The outro dies away before anyone speaks: the song ends at that silence, with a fade only
 *   long enough to avoid a click (828).
 * - The talking starts over the outro: the song plays on until the outro has died away. From the
 *   last sung word the voice track is replaced by the instruments, so the talking is taken out,
 *   and the sound fades from the last sung word to the outro's end; if that word is more than
 *   {@see self::LEAD_IN} s before the speech, from {@see self::LEAD_IN} s before it (3891).
 * - Where the talking follows the singing at once there is no pause to place the last sung word:
 *   it is taken to be the speech's start, an accepted imperfection (4451).
 * - Under the talking, the talking leaks into the instrument track as short spikes, so the outro
 *   is gone once half of a second is quiet (1966: heard +2.6 s, a strict second found +14.8 s).
 * - Taking the talking out leaves a trace of it, louder the louder the talking. The song ends once
 *   that trace would be heard through the fade, even if the outro plays on (3926, 3811, 2331).
 * - Ending at a silence, any voice left after the last sung word (a breath, a murmur) is taken out
 *   the same way (2858, 3586, 907), including at a silence cut the planner placed without reading the
 *   outro (3430, heard 12-12).
 * - A removal that would start inside held voice starts where that voice came back after a quiet: the
 *   talking was read as the last sung word (4642, heard 12-12). The cut does not move.
 * - A sudden noise breaking into the dying outro (a breath into the microphone, a knock) lands in
 *   the instrument track, which taking the voice out cannot touch: the song ends before it (173622).
 * - Where the recording itself cuts out of the music to digital silence, the song fades into the
 *   cut over up to 3 s, from no earlier than the end of the last sung word (1314, 637). A dropout the music comes back from is not the end (176320).
 * - Where the outro never dies away within the separated stretch (music under a prayer), there is
 *   no ending to find, and the cut before the speech stands.
 *
 * Boundaries were read on 4451, 3891 and 828 and heard on 11-08 (three rounds); the thresholds
 * below reproduce those readings.
 */
class SongEndOutro
{
    public const SILENCE = 'silence';

    public const UNDER_SPEECH = 'under_speech';

    public const RECORDING_CUT = 'recording_cut';

    /** A voice frame this far below the singing's level is quiet. */
    private const VOICE_QUIET_BELOW = 20.0;

    /** And always below this. */
    private const VOICE_QUIET_DB = -60.0;

    /**
     * Voice this loud, held {@see self::TALKING_HELD} s after a quiet below it, is heard over a dying outro
     * (journey 4, heard 12-12: 1725's "please sit down" ran −55 to −64 dB, 3430's −55).
     */
    private const VOICE_HEARD_DB = -62.0;

    /** A pause between singing and talking lasts at least this long. */
    public const PAUSE_SECONDS = 0.3;

    /**
     * Talking is followed back this far before a removal that starts partway through it (heard 25 December: 2794 kept
     * "Gents, are we"). Of 936 songs, the six where it began up to 2.5 s before and nobody heard the song's own words
     * were all talking; from 3.7 s on it was singing the decoder had misheard.
     */
    private const TALKING_BEFORE_REMOVAL = 3.0;

    /** A breath is never louder than this on the voice track (216555's was −52 dB, the talking after it −25). */
    public const BREATH_DB = -45.0;

    /** The voice track times the talking within this of the agreed onset. */
    private const PAUSE_TO_SPEECH = 1.0;

    /** Voice this long, not a click or a breath (828's 0.1 s blip before the talking). */
    private const VOICED_SECONDS = 0.2;

    /** Talking found on the voice track alone is voice held this long (a breath is shorter). */
    private const TALKING_HELD = 0.3;

    /** A sung phrase lasts at least this long... */
    private const SUNG_PHRASE_SECONDS = 0.5;

    /** ...and comes within this of the singing's level. */
    private const SUNG_PHRASE_BELOW = 10.0;

    /** The outro's level is read over this long before the singing stops. */
    public const OUTRO_REFERENCE = 3.0;

    /** The outro has died away this far below its level (828's fell 20 dB in the 2 s before the talking)... */
    private const OUTRO_GONE_BELOW = 20.0;

    /** ...for this long. */
    private const OUTRO_GONE_FOR = 1.0;

    /**
     * Once the talking has started, a second counts as quiet when this share of its frames are: the
     * talking leaks into the instrument track as short spikes, which kept 1966's outro "playing" 12 s
     * past its audible end (11-08).
     */
    private const OUTRO_GONE_SHARE_UNDER_SPEECH = 0.5;

    /** A noise breaks into the outro this far above its level (11-08). */
    private const NOISE_JUMP = 20.0;

    /** The talking taken out is heard above this, through the fade (11-08). */
    private const TALKING_HEARD_DB = -42.0;

    /** The song's sound has died away below this (journey 4, heard 12-13 and 12-14)... */
    private const SOUND_GONE_DB = -65.0;

    /** ...once nothing holds at or above it for this long; a shorter burst does not hold the end open (1289). */
    private const SOUND_HELD = 0.6;

    /** The sound is audibly ending while it holds at or above this for {@see self::AUDIBLE_HELD} s; the fade starts after. */
    private const AUDIBLE_DB = -50.0;

    private const AUDIBLE_HELD = 0.5;

    /** The end comes this long after the sound has died away... */
    private const SOUND_GONE_MARGIN = 0.3;

    /** ...and moves only when that is more than this earlier than the cut. */
    private const SOUND_GONE_MOVE = 0.3;

    /** The shortest fade at a sound that has died away. */
    private const SOUND_GONE_FADE = 0.5;

    /** The fade starts no earlier than this before the speech (operator, 11-08). */
    public const LEAD_IN = 4.0;

    /** Enough fade to avoid a click at a silence. */
    private const CLICK = 0.1;

    private const DIRECTION_FADE = 0.8;

    public const WORDLESS_PAUSE = 4.0;

    /** The recording is muted, not quiet, at or below this (a stream cut to digital silence). */
    private const DIGITAL_SILENCE_DB = -75.0;

    /** Music cut off, not dying away: within 0.3 s the sound falls this far below its level over the second before... */
    private const RECORDING_CUT_DROP = 30.0;

    /** ...to this (17 of 107 silences in the corpus; a natural decay is 10–20 dB in a second). */
    private const RECORDING_CUT_REACHES_DB = -70.0;

    /**
     * ...and the cut is faded over up to this long, so the music does not stop dead (operator, 11-08:
     * 1314), but never from before the last sung word ends (operator, 11-08): 637's singing stops
     * 0.3 s before its cut, so it fades over 0.3 s.
     */
    private const RECORDING_CUT_FADE = 3.0;

    /** A muted stretch that the music comes back from this abruptly was a dropout, not the end (176320, 175132)... */
    private const DROPOUT_RETURN_RISE = 25.0;

    /** ...when it comes back above this for half a second. */
    private const DROPOUT_RETURN_DB = -60.0;

    /** The song's own level is read from this far before a cut... */
    private const SONG_LEVEL_FROM = 8.0;

    /** ...to this far before it, clear of whatever the cut itself lands on. */
    private const SONG_LEVEL_TO = 1.5;

    /** Sound within this of the song's level is still the song; the accompaniment this far below it is not singing. */
    private const BELOW_THE_SONG = 10.0;

    /** Talking is looked for in this last stretch of a clip. */
    private const TALKING_WINDOW = 2.5;

    /** A voice that rises this far above the quietest of the {@see self::TALKING_QUIET_BEFORE} s before it has come back. */
    private const TALKING_RISE = 15.0;

    private const TALKING_QUIET_BEFORE = 1.5;

    /** Singing that carries on this long past a cut was cut short (4652, heard 12-12: "needs an extra 7 seconds or so"). */
    public const SINGING_PAST_THE_CUT = 3.0;

    /**
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}  $stems
     * @param  Ownership|null  $ownership
     * @param  float  $onset  Where the first agreed spoken word starts ({@see SongEndSpeechOnset::onset()})
     * @param  float  $cut  The cut the planner placed before the speech
     * @return array{time: float, fade_out: float, song_end_outro: string, speech: float, last_sung: float, outro_end: float, noise?: float, voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}}|null
     */
    public function ending(array $stems, float $onset, float $cut, ?array $ownership = null): ?array
    {
        $voice = $this->voice($stems, $onset);
        $ending = $this->endingWithVoice($stems, $voice['speech'], $voice['last_sung'], $cut);
        if ($ending === null || $ownership === null) {
            return $ending;
        }
        $words = app(SongEndSpokenWords::class)->inLastRun($ownership, $voice);
        if ($words === null) {
            return $ending;
        }
        $corrected = $this->endingWithVoice($stems, $voice['speech'], $words['last_sung'], $cut);

        // Ownership of voice cannot re-anchor an instrument-only natural silence (WP28 S).
        if ($ending['song_end_outro'] === self::SILENCE && ($corrected['song_end_outro'] ?? null) === self::SILENCE
            && ! isset($ending['voice_removal']) && ! isset($corrected['voice_removal'])) {
            return $ending;
        }
        // A corroborated lyric across the earlier removal refutes that ownership reading (WP28 L).
        if ($corrected !== null && isset($corrected['voice_removal']) && $words['last_sung'] < $voice['last_sung']
            && app(SongTailLastLyric::class)->crossesOwnership($ownership, $words['last_sung'], $corrected['time'], $stems['start'])) {
            return $ending;
        }

        return $corrected;
    }

    /**
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}  $stems
     * @return array{time: float, fade_out: float, song_end_outro: string, speech: float, last_sung: float, outro_end: float, noise?: float, voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}}|null
     */
    private function endingWithVoice(array $stems, float $speech, float $lastSung, float $cut): ?array
    {
        $outroEnd = $this->outroEnd($stems, min($lastSung, $cut), $speech);
        if ($outroEnd === null) {
            return null;
        }
        $noise = $this->noiseAfterTheSinging($stems, $lastSung, $outroEnd);
        $found = ['speech' => $speech, 'last_sung' => $lastSung, 'outro_end' => $outroEnd];
        if ($noise !== null) {
            $found['noise'] = $noise;
            $outroEnd = $noise;
        }
        $removal = ['from' => $this->whereTheVoiceCameBack($stems, $lastSung), 'instruments' => $stems['instruments'], 'instruments_start' => $stems['start']];
        $voiceLeft = $outroEnd < $speech && $this->voiceAfterTheSinging($stems, $lastSung, $outroEnd, $speech);
        if ($outroEnd < $speech && $this->recordingCutAt($stems, $outroEnd)) {
            $fadeFrom = max($outroEnd - self::RECORDING_CUT_FADE, min($lastSung, $outroEnd));
            $ending = ['time' => $outroEnd, 'fade_out' => round(max(self::CLICK, $outroEnd - $fadeFrom), 3), 'song_end_outro' => self::RECORDING_CUT, ...$found];

            return $voiceLeft ? [...$ending, 'voice_removal' => $removal] : $ending;
        }
        if ($outroEnd < $speech) {
            $ending = ['time' => $outroEnd, 'fade_out' => self::CLICK, 'song_end_outro' => self::SILENCE, ...$found];

            return $voiceLeft ? [...$ending, 'voice_removal' => $removal] : $ending;
        }
        $fadeFrom = max($lastSung, $speech - self::LEAD_IN);
        $end = $this->endBeforeTheTalkingShows($stems, $fadeFrom, $speech, $outroEnd);

        return ['time' => $end, 'fade_out' => round(max(self::CLICK, $end - $fadeFrom), 3), 'song_end_outro' => self::UNDER_SPEECH, ...$found,
            'voice_removal' => $removal];
    }

    /**
     * How a song ends where no speech is agreed after its cut, but the song may carry on past it
     * (1780, heard 11-09). The talking is where the voice comes back, held, after a pause following the
     * cut; the outro is read from the later of the cut and the last sung word, so the song never ends
     * before its singing (4562). Only an outro that dies before that talking, at a silence or where the
     * recording cuts out, ends the song: under the talking, the new ending was preferred 6 times and the
     * cut 8 in 27 heard, with nothing measured to tell them apart (three rounds, 11-09), so the cut stands.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}  $stems
     * @param  Ownership|null  $ownership
     * @return array{time: float, fade_out: float, song_end_outro: string, speech: float, last_sung: float, outro_end: float, noise?: float, voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}}|null
     */
    public function endingFromTheVoiceTrack(array $stems, float $cut, ?array $ownership = null): ?array
    {
        $talking = $this->talkingAfter($stems, $cut);
        if ($talking === null) {
            return null;
        }
        $voice = $this->voice($stems, $talking);
        $selected = $this->endingWithVoice($stems, $voice['speech'], $voice['last_sung'], max($cut, $voice['last_sung']));
        // Word ownership corrects a selected ending; it never revives an outro E30 rejected.
        if (! in_array($selected['song_end_outro'] ?? null, [self::SILENCE, self::RECORDING_CUT], true)) {
            return null;
        }
        $words = app(SongEndSpokenWords::class)->inLastRun($ownership, $voice);
        if ($words === null) {
            return $selected;
        }
        // No earlier kept sound: ownership placed this run after the singing, so leave out its opening too (E32).
        if ($words['sounds'] === [] && $words['last_sung'] < $words['speech'] - 0.001) {
            $time = round($words['last_sung'] - SongEndSpeechOnset::LEAD, 3);

            return ['time' => $time, 'fade_out' => self::CLICK, 'song_end_outro' => self::UNDER_SPEECH,
                'speech' => $words['last_sung'], 'last_sung' => $words['last_sung'], 'outro_end' => $selected['outro_end']];
        }
        $speech = $words['speech'];
        $lastSung = $words['last_sung'];
        $ending = $this->endingWithVoice($stems, $speech, $lastSung, max($cut, $lastSung));
        if (in_array($ending['song_end_outro'] ?? null, [self::SILENCE, self::RECORDING_CUT], true)
            && $ending['time'] <= $speech + 1e-6) {
            return $ending;
        }
        $time = $lastSung <= $speech - SongEndSpeechOnset::LEAD ? min($cut, $speech - SongEndSpeechOnset::LEAD) : ($lastSung + $speech) / 2;
        $sounds = array_filter($words['sounds'], static fn (float $sound): bool => $sound <= $time);
        $sound = $sounds === [] ? $time : max($sounds);

        return ['time' => round($time, 3), 'fade_out' => round(max(self::CLICK, min(1.5, $time - $sound)), 3),
            'song_end_outro' => self::UNDER_SPEECH, 'speech' => $speech, 'last_sung' => $lastSung, 'outro_end' => $ending['outro_end'] ?? $time];
    }

    /**
     * Speech inside a fade (C1, heard 14 November): the held voice return must also have a
     * non-lyric word heard by independent decodes. Keep the last sung sound, then end before
     * that return, fading only after the last sung sound. Without that evidence the existing cut stands.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db?: list<float>, instruments?: array{disk: string, path: string}}  $stems
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, words: list<array{start: float, end: float, word: string}>}>  $decodes
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array<string, mixed>|null
     */
    public function beforeFadeSpeech(array $stems, array $decision, array $decodes, ?string $lyrics, array $cues = []): ?array
    {
        $fade = ! isset($decision['voice_removal']) && ($decision['fade_out'] ?? 0.0) > self::CLICK + 1e-6
            ? $this->speechInFade($stems, $decision, $decodes, $lyrics) : null;
        $direction = $this->spokenDirection($stems, $fade['time'] ?? $decision['time'], $decodes, $lyrics, $cues);
        $gap = $direction === null && $fade === null && trim($lyrics ?? '') !== ''
            ? $this->isolatedReturn($stems, $decision) : null;
        $direction ??= $gap;
        $margin = $gap === null ? self::CLICK : self::DIRECTION_FADE;
        if ($direction === null || $direction - SongEndSpeechOnset::LEAD - $margin <= ($decision['last_lyric']['end'] ?? 0.0)) {
            return $fade;
        }

        $time = round($direction - SongEndSpeechOnset::LEAD, 3);
        $prior = array_diff_key($decision, array_flip(['song_end_outro', 'speech', 'last_sung', 'outro_end', 'noise']));
        if (($prior['voice_removal']['from'] ?? INF) >= $time) {
            unset($prior['voice_removal']);
        }

        if ($gap !== null) {
            return [...$prior, 'time' => $time, 'fade_out' => self::DIRECTION_FADE,
                'fade_speech' => ['time' => $decision['time'], 'talking' => $gap, 'basis' => 'isolated_return']];
        }

        $until = $time;
        if (! isset($prior['voice_removal']) && isset($stems['instruments'])) {
            $until = min($decision['time'], round($time + self::DIRECTION_FADE, 3));
            $prior['voice_removal'] = ['from' => $time, 'instruments_start' => $stems['start'], 'instruments' => $stems['instruments']];
        }

        return [...$prior, 'time' => $until, 'fade_out' => max(self::CLICK, round($until - $time, 3)),
            'fade_speech' => ['time' => $decision['time'], 'talking' => $direction, 'basis' => 'spoken_direction']];
    }

    /**
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, words: list<array{start: float, end: float, word: string}>}>  $decodes
     * @return array<string, mixed>|null
     */
    private function speechInFade(array $stems, array $decision, array $decodes, ?string $lyrics): ?array
    {
        $talking = $this->talkingAfter($stems, $decision['time'] - $decision['fade_out']);
        if ($talking === null || $talking >= $decision['time'] - self::CLICK
            || ! app(SongEndSpokenWords::class)->nearTalking($decodes, $talking, $lyrics)) {
            return null;
        }
        $time = round(max($talking - SongEndSpeechOnset::LEAD, $decision['last_sound'] ?? 0.0), 3);
        if ($time >= $decision['time'] - 1e-6) {
            return null;
        }

        return [...$decision, 'time' => $time,
            'fade_out' => round(max(self::CLICK, min(1.5, $time - ($decision['last_sound'] ?? $time))), 3),
            'fade_speech' => ['time' => $decision['time'], 'talking' => $talking]];
    }

    /**
     * A short interjection can go untranscribed in the long pause before the next speaker.
     * Require quiet voice on both sides and the backing to fall away during the return.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db?: list<float>, instruments?: array{disk: string, path: string}}  $stems
     * @param  array<string, mixed>  $decision
     */
    private function isolatedReturn(array $stems, array $decision): ?float
    {
        $pause = $decision['chosen_pause'] ?? null;
        $cut = $decision['time'];
        $step = $stems['frame_seconds'];
        if (($decision['reason'] ?? null) !== EdgeReason::SongEndFade->value || $step <= 0.0
            || ! isset($pause['start'], $pause['end'], $decision['speech_cue']['start'], $stems['instruments_db'], $stems['instruments'])
            || isset($decision['voice_removal']) || $decision['speech_cue']['start'] < $cut
            || $cut - $pause['start'] < self::WORDLESS_PAUSE || $pause['end'] < $cut) {
            return null;
        }

        $rise = $this->voiceReturnNear($stems, $pause['start'], $cut);
        if ($rise === null || abs($rise - $pause['start']) > 0.5) {
            return null;
        }
        $first = (int) round(($rise - $stems['start']) / $step);
        $second = max(1, (int) round(1.0 / $step));
        $voice = $stems['voice_db'];
        $music = $stems['instruments_db'];
        if ($first < 2 * $second || $first + 3 * $second > min(count($voice), count($music))) {
            return null;
        }
        $before = array_slice($voice, $first - 2 * $second, 2 * $second);
        $during = array_slice($voice, $first, $second);
        $after = array_slice($voice, $first + 2 * $second, $second);
        $backing = array_slice($music, $first - $second, $second);
        $decay = array_slice($music, $first + $second, $second);
        if ($before === [] || $during === [] || $after === [] || $backing === [] || $decay === []
            || max($before) >= self::VOICE_QUIET_DB || min($during) < self::VOICE_HEARD_DB
            || max($after) >= self::VOICE_QUIET_DB || max($decay) > max($backing) - 6.0) {
            return null;
        }

        return $rise;
    }

    /** @param  list<array{start: float, end: float, text: string}>  $cues */
    public function hasDirection(array $cues, float $cut): bool
    {
        return array_any($cues, static fn (array $cue): bool => $cue['start'] < $cut && $cue['start'] >= $cut - 12.0
            && preg_match('/\b(?:remain|stay) standing\b|^heavenly father\b/i', trim($cue['text'])) === 1);
    }

    /**
     * Directions can precede the fade by a whole sentence. Require the service cue and a
     * separately decoded phrase, then place the cut from the voice track, not the cue clock.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     * @param  list<array{start: float, end: float, words: list<array{start: float, end: float, word: string}>}>  $decodes
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function spokenDirection(array $stems, float $cut, array $decodes, ?string $lyrics, array $cues): ?float
    {
        if (trim($lyrics ?? '') === '' || $stems['frame_seconds'] <= 0.0) {
            return null;
        }
        foreach ($cues as $cue) {
            if ($cue['start'] >= $cut || $cue['start'] < $cut - 12.0) {
                continue;
            }
            if (preg_match('/\b(remain|stay) standing\b/i', $cue['text'], $match)) {
                $phrase = strtolower($match[0]);
            } elseif (preg_match('/^heavenly father\b/i', trim($cue['text']))) {
                $phrase = "let's pray";
            } else {
                continue;
            }
            if (str_contains((string) preg_replace("/[^a-z']+/", ' ', strtolower((string) $lyrics)), $phrase)) {
                continue;
            }
            foreach ($decodes as $decode) {
                $previous = null;
                foreach ($decode['words'] as $word) {
                    if ($previous !== null && $previous['end'] > $previous['start'] && $previous['end'] - $previous['start'] <= 1.0
                        && $previous['start'] > $decode['start'] && $word['end'] < $decode['end']
                        && $previous['start'] >= max($cut - 9.0, $cue['start'] - 0.5)
                        && $previous['start'] < $cut && $word['start'] > $previous['start'] && $word['start'] - $previous['start'] <= 1.0
                        && $word['end'] > $word['start'] && $word['end'] - $word['start'] <= 1.0
                        && strtolower(trim($previous['word']).' '.rtrim(trim($word['word']), '.,!?')) === $phrase) {
                        $return = $this->voiceReturnNear($stems, $previous['start'], $cut);
                        if ($return !== null) {
                            return $return;
                        }
                    }
                    $previous = $word;
                }
            }
        }

        return null;
    }

    /** @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems */
    private function voiceReturnNear(array $stems, float $word, float $cut): ?float
    {
        $step = $stems['frame_seconds'];
        $voice = $stems['voice_db'];
        $pause = (int) ceil(self::PAUSE_SECONDS / $step);
        $held = (int) ceil(self::TALKING_HELD / $step);
        $first = max($pause, (int) floor(($word - 1.5 - $stems['start']) / $step));
        for ($i = $first; $i + $held <= count($voice); $i++) {
            $time = $stems['start'] + $i * $step;
            if ($time >= min($cut - self::CLICK, $word + 1.5)) {
                break;
            }
            $before = array_slice($voice, $i - $pause, $pause);
            $rise = array_slice($voice, $i, $held);
            if ($before !== [] && $rise !== [] && max($before) < -46.0
                && min($rise) >= -56.0 && max($rise) >= -50.0 && max($rise) - max($before) >= 6.0) {
                return round($time, 3);
            }
        }

        return null;
    }

    /**
     * Voice left before a cut placed at a silence, where the planner read no outro (journey 4, heard 12-12:
     * 3430 kept "please sit down" at −55 dB under a dying outro, 35 dB below the singing). After the last sung
     * phrase, voice held at {@see self::VOICE_HEARD_DB} or above for {@see self::TALKING_HELD} s, following a
     * {@see self::PAUSE_SECONDS} s quiet, is taken out from {@see self::PAUSE_SECONDS} s before it comes back, as
     * at an outro's silence (2858, 3586, 907). Starting there, not where the quiet began, keeps the instruments
     * stem from replacing a whole outro the voice is silent in (3430's would have started 25 s before its cut).
     * The cut is not moved. Null when nothing is heard there (1435).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments: array{disk: string, path: string}}  $stems
     * @return array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null
     */
    public function voiceLeftBeforeTheCut(array $stems, float $cut): ?array
    {
        $voice = $stems['voice_db'];
        $step = $stems['frame_seconds'];
        $end = max(0, min(count($voice), (int) floor(($cut - $stems['start']) / $step + 1e-6)));
        $sungRuns = [];
        $lastSung = $this->lastSung($voice, 0, $end, $step, $sungRuns);
        $pause = (int) round(self::PAUSE_SECONDS / $step);
        $held = (int) round(self::TALKING_HELD / $step);
        $quiet = 0;
        for ($index = $lastSung; $index + $held <= $end; $index++) {
            if ($voice[$index] < self::VOICE_HEARD_DB) {
                $quiet++;

                continue;
            }
            if ($quiet >= $pause && array_all(array_slice($voice, $index, $held), static fn (float $db): bool => $db >= self::VOICE_HEARD_DB)
                && $this->runsOnToTheCut($voice, $index, $end, $pause)) {
                return ['from' => round($stems['start'] + ($index - $pause) * $step, 3), 'instruments' => $stems['instruments'], 'instruments_start' => $stems['start']];
            }
            $quiet = 0;
        }

        return null;
    }

    /**
     * A cut before the next line may still keep the speaker's preceding words (3265).
     * Require the same voice return after a pause and against the quieter accompaniment.
     *
     * @param  list<array{start: float, end: float, words: list<array{start: float, end: float, word: string}>}>  $decodes
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}  $stems
     * @return array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null
     */
    public function voiceBeforeSpokenLine(array $stems, float $cut, ?float $onset, array $decodes, string $lyrics): ?array
    {
        $removal = $this->voiceLeftBeforeTheCut($stems, $cut);
        $talking = $this->talkingInTheClip($stems, $cut, null);
        if ($removal === null || $talking === null
            || abs($talking - $removal['from'] - self::PAUSE_SECONDS) > 1e-6
            || $this->singingPastTheCut($stems, $cut) >= self::SINGING_PAST_THE_CUT) {
            return null;
        }

        if (! app(SongEndSpokenWords::class)->nearTalking($decodes, $talking, $lyrics)) {
            return null;
        }

        // A soft opening can precede the rise (3475). Only reach back through quiet voice frames.
        if ($onset !== null && $onset < $removal['from']) {
            $first = (int) floor(($onset - $stems['start']) / $stems['frame_seconds'] + 1e-6);
            $until = (int) round(($removal['from'] - $stems['start']) / $stems['frame_seconds']);
            if ($first < 0 || $talking - $onset > self::TALKING_WINDOW) {
                return null;
            }
            for ($index = $first; $index < $until; $index++) {
                if ($stems['voice_db'][$index] >= self::VOICE_HEARD_DB) {
                    return null;
                }
            }
            $removal['from'] = $onset;
        }

        return $removal;
    }

    /**
     * Where a song's sound has died away before its cut (journey 4): the end comes {@see self::SOUND_GONE_MARGIN} s
     * after the voice it keeps and the instruments last held at {@see self::SOUND_GONE_DB} dB, and fades from where
     * they last held at {@see self::AUDIBLE_DB} dB, so the fade follows the sound's own decay. Voice the plan takes
     * out from `$removalFrom` holds nothing open.
     *
     * Heard 12-13: an end 0.3 s after the last sound at −50 dB was better over near silence, but clipped a held last
     * note or word still dying away (1648, 1030, 2484) and a short fade over a natural decay was "too sudden"
     * (336104). Heard 12-14 at this rule's point: 22 of 25 ends better, 3 either.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>}  $stems
     * @return array{time: float, fade_out: float, audible_until: float}|null Null where the end would move by {@see self::SOUND_GONE_MOVE} s or less
     */
    public function whereTheSoundDiesAway(array $stems, float $cut, ?float $removalFrom): ?array
    {
        $step = $stems['frame_seconds'];
        $end = max(0, min(count($stems['voice_db']), count($stems['instruments_db']), (int) floor(($cut - $stems['start']) / $step + 1e-6)));
        $held = (int) round(self::SOUND_HELD / $step);
        $audible = (int) round(self::AUDIBLE_HELD / $step);
        $run = $audibleRun = 0;
        $soundUntil = $audibleUntil = null;
        for ($index = 0; $index < $end; $index++) {
            $time = $stems['start'] + $index * $step;
            $voice = $removalFrom !== null && $time >= $removalFrom - 1e-6 ? -INF : $stems['voice_db'][$index];
            $sound = max($stems['instruments_db'][$index], $voice);
            $run = $sound >= self::SOUND_GONE_DB ? $run + 1 : 0;
            $audibleRun = $sound >= self::AUDIBLE_DB ? $audibleRun + 1 : 0;
            $soundUntil = $run >= $held ? $index + 1 : $soundUntil;
            $audibleUntil = $audibleRun >= $audible ? $index + 1 : $audibleUntil;
        }
        if ($soundUntil === null) {
            return null;
        }
        $time = round(min($cut, $stems['start'] + $soundUntil * $step + self::SOUND_GONE_MARGIN), 3);
        if ($cut - $time <= self::SOUND_GONE_MOVE + 1e-6) {
            return null;
        }
        $fadeFrom = $audibleUntil === null ? $time - self::SOUND_GONE_FADE : $stems['start'] + $audibleUntil * $step;

        return ['time' => $time, 'fade_out' => round(max(self::SOUND_GONE_FADE, $time - $fadeFrom), 3), 'audible_until' => round($fadeFrom, 3)];
    }

    /**
     * Where talking comes back inside the last {@see self::TALKING_WINDOW} s of a clip, before any voice removal
     * starts (journey 4 step 5, replayed 12-15). It is a voice held at {@see self::VOICE_HEARD_DB} dB or above for
     * {@see self::TALKING_HELD} s, {@see self::TALKING_RISE} dB above the quietest of the
     * {@see self::TALKING_QUIET_BEFORE} s before it, while the accompaniment is more than
     * {@see self::BELOW_THE_SONG} dB below the song's own level. A singer's next line rises the same way but over the
     * music: without the accompaniment condition 16 of 144 ends heard fine at their cut were caught, with it 8,
     * while all three heard keeping speech (939, 2500, 4616) still are. Null when no talking is in the clip.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>}  $stems
     */
    public function talkingInTheClip(array $stems, float $cut, ?float $removalFrom): ?float
    {
        $voice = $stems['voice_db'];
        $instruments = $stems['instruments_db'];
        $song = $this->songLevel($stems, $cut);
        if ($song === null) {
            return null;
        }
        $step = $stems['frame_seconds'];
        $frames = min(count($voice), count($instruments));
        $at = static fn (float $time): int => max(0, min($frames, (int) floor(($time - $stems['start']) / $step + 1e-6)));
        $held = (int) round(self::TALKING_HELD / $step);
        $before = (int) round(self::TALKING_QUIET_BEFORE / $step);
        for ($index = max($before, $at($cut - self::TALKING_WINDOW)); $index + $held <= $at($cut); $index++) {
            $time = $stems['start'] + $index * $step;
            if ($removalFrom !== null && $time >= $removalFrom - 1e-6) {
                break;
            }
            $voiced = array_slice($voice, $index, $held);
            $quietBefore = array_slice($voice, $index - $before, $before);
            $music = array_slice($instruments, $index, $held);
            if ($voiced === [] || $quietBefore === [] || $music === []) {
                break;
            }
            $level = min($voiced);
            if ($level >= self::VOICE_HEARD_DB && min($quietBefore) <= $level - self::TALKING_RISE
                && max($music) < $song['instruments'] - self::BELOW_THE_SONG) {
                return round($time, 3);
            }
        }

        return null;
    }

    /**
     * How long the singing carries on past a cut: voice and accompaniment both within {@see self::BELOW_THE_SONG} dB of
     * the song's own level, through dips of up to {@see self::PAUSE_SECONDS} s. Speech after a song has no
     * accompaniment under it, so it does not count (journey 4, replayed 12-15).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>}  $stems
     */
    public function singingPastTheCut(array $stems, float $cut): float
    {
        $song = $this->songLevel($stems, $cut);
        $voice = $stems['voice_db'];
        $instruments = $stems['instruments_db'];
        $frames = min(count($voice), count($instruments));
        if ($song === null || $frames === 0) {
            return 0.0;
        }
        $step = $stems['frame_seconds'];
        $first = max(0, min($frames - 1, (int) floor(($cut - $stems['start']) / $step + 1e-6)));
        $last = $first;
        $missed = 0.0;
        for ($index = $first; $index < $frames; $index++) {
            if ($voice[$index] >= $song['voice'] - self::BELOW_THE_SONG && $instruments[$index] >= $song['instruments'] - self::BELOW_THE_SONG) {
                $last = $index;
                $missed = 0.0;
            } elseif (($missed += $step) > self::PAUSE_SECONDS + 1e-6) {
                break;
            }
        }

        return round(($last - $first) * $step, 2);
    }

    /**
     * The song's voice and accompaniment levels before a cut, or null when the stems do not reach back that far.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>}  $stems
     * @return array{voice: float, instruments: float}|null
     */
    private function songLevel(array $stems, float $cut): ?array
    {
        $frames = min(count($stems['voice_db']), count($stems['instruments_db']));
        $at = static fn (float $time): int => max(0, min($frames, (int) floor(($time - $stems['start']) / $stems['frame_seconds'] + 1e-6)));
        $from = $at($cut - self::SONG_LEVEL_FROM);
        $length = $at($cut - self::SONG_LEVEL_TO) - $from;
        if ($length <= 0) {
            return null;
        }

        return ['voice' => $this->median(array_slice($stems['voice_db'], $from, $length)),
            'instruments' => $this->median(array_slice($stems['instruments_db'], $from, $length))];
    }

    /**
     * Whether voice that came back at `$from` is still there at the cut: no {@see self::PAUSE_SECONDS} s quiet
     * after it. Talking the cut runs into is (3430, 1725); a cough or breath followed by quiet is not (1291,
     * 3528 and 1289, heard right with theirs, replay 12-12).
     *
     * @param  list<float>  $voice
     */
    private function runsOnToTheCut(array $voice, int $from, int $end, int $pause): bool
    {
        $quiet = 0;
        for ($index = $from; $index < $end; $index++) {
            $quiet = $voice[$index] < self::VOICE_HEARD_DB ? $quiet + 1 : 0;
            if ($quiet >= $pause) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where the voice that removal would start inside came back (journey 4, heard 12-12): 4642's talking ("do
     * please") came back at 1286.23 s after a quiet, and the last sung word was placed 0.3 s into it, so the
     * removal let "do" through. A removal starting in held voice starts instead where that voice came back,
     * after {@see self::PAUSE_SECONDS} s below {@see self::VOICE_QUIET_DB}, if that is within
     * `$reach` s. A removal starting in quiet, or singing running unbroken into talking
     * (4451), is left as it is.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     */
    private function whereTheVoiceCameBack(array $stems, float $from, float $reach = self::PAUSE_TO_SPEECH): float
    {
        $voice = $stems['voice_db'];
        $step = $stems['frame_seconds'];
        $at = (int) floor(($from - $stems['start']) / $step + 1e-6);
        if (! isset($voice[$at]) || $voice[$at] <= self::VOICE_QUIET_DB) {
            return $from;
        }
        $back = $at;
        while ($back > 0 && $voice[$back - 1] > self::VOICE_QUIET_DB) {
            $back--;
        }
        $pause = (int) round(self::PAUSE_SECONDS / $step);
        $quiet = array_slice($voice, max(0, $back - $pause), min($pause, $back));
        if ($back === $at || ($at - $back) * $step > $reach + 1e-6 || count($quiet) < $pause
            || ! array_all($quiet, static fn (float $db): bool => $db <= self::VOICE_QUIET_DB)) {
            return $from;
        }

        return round($stems['start'] + $back * $step, 3);
    }

    /**
     * Where talking the plan takes out only in part began, up to {@see self::TALKING_BEFORE_REMOVAL} s before the removal;
     * null when the removal already starts with it. The caller says it is not singing.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     */
    public function talkingBeganBefore(array $stems, float $from): ?float
    {
        $began = $this->whereTheVoiceCameBack($stems, $from, self::TALKING_BEFORE_REMOVAL);

        return $began < $from - 1e-6 ? $began : null;
    }

    /**
     * An end whose removal starts where the talking began. The longer stretch leaves a longer trace, so the fade starts
     * there too, and the song ends sooner where that trace would be heard ({@see self::endBeforeTheTalkingShows()}). Where
     * that leaves next to nothing after it, the song ends before the talking and the breath taken for it.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function takenOutFrom(array $stems, array $decision, float $began): array
    {
        $cut = (float) $decision['time'];
        $end = $this->endBeforeTheTalkingShows($stems, $began, $began, $cut);
        // Too little left to fade: only the speaker's first sound would be heard (977, 25 December).
        $stops = $end - $began < self::SOUND_GONE_FADE;
        $before = $stops ? $this->beforeTheBreath($stems, $began) : $end;
        // A fade already under way there still hides what it was hiding (2763).
        $fading = $before - ($cut - ($decision['fade_out'] ?? 0.0));
        $moved = $stops
            ? [...array_diff_key($decision, ['voice_removal' => true]), 'time' => $before, 'fade_out' => round(max(self::CLICK, $fading), 3)]
            : [...$decision, 'time' => $end, 'fade_out' => round($end - $began, 3), 'voice_removal' => [...$decision['voice_removal'], 'from' => $began]];

        return $moved['time'] < $cut - 1e-6 ? [...$moved, 'fade_speech' => ['time' => $decision['fade_speech']['time'] ?? $cut, 'talking' => $began, 'basis' => 'talking_began']] : $moved;
    }

    /**
     * Where the breath taken before the talking starts: the soft sound that follows a pause on the voice track, never
     * as loud as a voice, so a last sung word is not taken for one. With none heard, a little before the talking.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     */
    private function beforeTheBreath(array $stems, float $began): float
    {
        $voice = $stems['voice_db'];
        $step = $stems['frame_seconds'];
        $at = (int) round(($began - $stems['start']) / $step);
        $pause = (int) round(self::PAUSE_SECONDS / $step);

        $quiet = 0;
        for ($index = $at - 1; $index >= $pause && isset($voice[$index]) && $voice[$index] <= self::BREATH_DB; $index--) {
            $quiet = $voice[$index] <= self::VOICE_QUIET_DB ? $quiet + 1 : 0;
            if ($quiet > $pause) {
                break;
            }
            if ($voice[$index] > self::VOICE_QUIET_DB
                && array_all(array_slice($voice, $index - $pause, $pause), static fn (float $db): bool => $db <= self::VOICE_QUIET_DB)) {
                return round($stems['start'] + $index * $step, 3);
            }
        }

        return round($began - SongEndSpeechOnset::LEAD, 3);
    }

    /**
     * Where the voice comes back after the cut: held for {@see self::TALKING_HELD} s after at least
     * {@see self::PAUSE_SECONDS} s of quiet, judged against the singing's level before the cut.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     */
    private function talkingAfter(array $stems, float $cut): ?float
    {
        $voice = $stems['voice_db'];
        $step = $stems['frame_seconds'];
        $first = max(0, min(count($voice), (int) floor(($cut - $stems['start']) / $step)));
        $singing = array_slice($voice, 0, $first);
        sort($singing);
        $level = $singing === [] ? self::VOICE_QUIET_DB : $singing[(int) floor(0.9 * (count($singing) - 1))];
        $active = static fn (float $db): bool => $db > $level - self::VOICE_QUIET_BELOW && $db > self::VOICE_QUIET_DB;
        $pause = (int) round(self::PAUSE_SECONDS / $step);
        $held = (int) round(self::TALKING_HELD / $step);
        $quiet = 0;
        for ($index = $first; $index + $held <= count($voice); $index++) {
            if (! $active($voice[$index])) {
                $quiet++;

                continue;
            }
            if ($quiet >= $pause && array_all(array_slice($voice, $index, $held), $active)) {
                return round($stems['start'] + $index * $step, 3);
            }
            $quiet = 0;
        }

        return null;
    }

    /**
     * The latest end, no later than the outro's, at which the talking taken out stays inaudible: the
     * separation leaves a trace of the talking in the instrument track that scales with how loud the
     * talking is, so the fade must have turned it down far enough. Measured as the 90th percentile,
     * over the talking until the end, of the voice level plus the fade's gain (11-08: the six endings
     * heard as bad were −41 to −29 dB, all but one heard as fine −43 dB or quieter).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     */
    private function endBeforeTheTalkingShows(array $stems, float $fadeFrom, float $speech, float $outroEnd): float
    {
        $step = $stems['frame_seconds'];
        for ($end = $outroEnd; $end > $speech + 1e-6; $end = round($end - $step, 3)) {
            $heard = [];
            for ($time = $speech; $time < $end - 1e-6; $time = round($time + $step, 3)) {
                $db = $stems['voice_db'][(int) floor(($time - $stems['start']) / $step + 1e-6)] ?? null;
                if ($db !== null) {
                    $gain = max(1e-4, 1 - ($time - $fadeFrom) / max(1e-3, $end - $fadeFrom));
                    $heard[] = $db + 20 * log10($gain);
                }
            }
            if ($heard === []) {
                return $end;
            }
            sort($heard);
            if ($heard[(int) floor(0.9 * (count($heard) - 1))] <= self::TALKING_HEARD_DB) {
                return $end;
            }
        }

        return max($speech, $fadeFrom);
    }

    /**
     * Where the talking starts and the singing stopped, on the voice track. The talking starts where
     * the voice comes back within {@see self::PAUSE_TO_SPEECH} s of the agreed onset (the aligned words
     * place it, the voice track times it: 828's agreed onset was 0.7 s early). The singing stopped where
     * the quiet before it began; a quiet shorter than {@see self::PAUSE_SECONDS} s is no pause, and the
     * singing is taken to run into the talking (4451).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     * @return array{speech: float, last_sung: float, frame_seconds: float, sung_runs?: list<array{start: float, end: float}>}
     */
    public function voice(array $stems, float $onset): array
    {
        $voice = $stems['voice_db'];
        $step = $stems['frame_seconds'];
        $at = static fn (float $time): int => max(0, min(count($voice), (int) floor(($time - $stems['start']) / $step)));
        $time = static fn (int $index): float => round($stems['start'] + $index * $step, 3);
        $heard = array_slice($voice, $at($onset - 6.0), $at($onset + 2.0) - $at($onset - 6.0));
        if ($heard === []) {
            return ['speech' => $onset, 'last_sung' => $onset, 'frame_seconds' => $step];
        }
        sort($heard);
        $level = $heard[(int) floor(0.9 * (count($heard) - 1))];
        $active = static fn (float $db): bool => $db > $level - self::VOICE_QUIET_BELOW && $db > self::VOICE_QUIET_DB;
        $speech = null;
        $voiced = (int) round(self::VOICED_SECONDS / $step);
        for ($index = $at($onset - self::PAUSE_TO_SPEECH); $index < $at($onset + self::PAUSE_TO_SPEECH); $index++) {
            if (($index === 0 || ! $active($voice[$index - 1]))
                && array_all(array_slice($voice, $index, $voiced), $active) && count(array_slice($voice, $index, $voiced)) === $voiced) {
                $speech = $index;
                break;
            }
        }
        if ($speech === null) {
            return ['speech' => $onset, 'last_sung' => $onset, 'frame_seconds' => $step];
        }

        $sungRuns = [];
        $lastSung = $this->lastSung($voice, $at($onset - 6.0), $speech, $step, $sungRuns);

        return ['speech' => $time($speech), 'last_sung' => $time($lastSung), 'frame_seconds' => $step,
            'sung_runs' => array_map(static fn (array $run): array => ['start' => $time($run['start']), 'end' => $time($run['end'])], $sungRuns)];
    }

    /**
     * The frame after the last sung phrase before the talking at `$speech`. Voice is judged against the
     * singing's own level, over the whole separated stretch before the talking: against the talking's, quiet singing read as silence
     * (1966: singing at −50 dB under talking at −23). A sung phrase lasts {@see self::SUNG_PHRASE_SECONDS}
     * s and comes within {@see self::SUNG_PHRASE_BELOW} dB of that level, so a breath before the talking
     * is not one (173622). Voice running into the talking is the talking's start, unless no pause
     * separates it from the singing at all (4451): then the singing is taken to run into the talking.
     * With no sung phrase in the stretch, the singing stopped before it, at its start (2312).
     *
     * @param  list<float>  $voice
     * @param  list<array{start: int, end: int}>  $sungRuns
     */
    private function lastSung(array $voice, int $first, int $speech, float $step, array &$sungRuns): int
    {
        $before = array_slice($voice, $first, max(0, $speech - $first));
        if ($before === []) {
            return $speech;
        }
        $sorted = array_slice($voice, 0, $speech);
        sort($sorted);
        $level = $sorted[(int) floor(0.9 * (count($sorted) - 1))];
        $active = static fn (float $db): bool => $db > $level - self::VOICE_QUIET_BELOW && $db > self::VOICE_QUIET_DB;
        $pause = (int) round(self::PAUSE_SECONDS / $step);
        $runs = [];
        foreach ($before as $offset => $db) {
            if (! $active($db)) {
                continue;
            }
            $index = $first + $offset;
            if ($runs !== [] && $index - $runs[array_key_last($runs)]['end'] < $pause) {
                $runs[array_key_last($runs)]['end'] = $index + 1;

                continue;
            }
            $runs[] = ['start' => $index, 'end' => $index + 1];
        }
        if ($runs !== [] && $speech - $runs[array_key_last($runs)]['end'] < $pause) {
            if (count($runs) === 1 && $runs[0]['start'] - $first < $pause) {
                return $speech;
            }
            array_pop($runs);
        }
        $sung = array_filter($runs, fn (array $run): bool => ($run['end'] - $run['start']) * $step >= self::SUNG_PHRASE_SECONDS - 0.001
            && array_reduce(array_slice($voice, $run['start'], $run['end'] - $run['start']), static fn (float $peak, float $db): float => max($peak, $db), -INF) >= $level - self::SUNG_PHRASE_BELOW);

        $sungRuns = array_values(array_map(static fn (array $run): array => ['start' => $run['start'], 'end' => $run['end']], $sung));

        return $sung === [] ? $first : $sung[array_key_last($sung)]['end'];
    }

    /**
     * Where the instruments have died away, after `$from`: the first frame from which they stay
     * {@see self::OUTRO_GONE_BELOW} dB below their level before `$from` for {@see self::OUTRO_GONE_FOR} s,
     * or, before the talking, until it starts: the talking leaks into the instrument track (828).
     *
     * @param  array{start: float, frame_seconds: float, instruments_db: list<float>}  $stems
     */
    public function outroEnd(array $stems, float $from, ?float $speech = null): ?float
    {
        $instruments = $stems['instruments_db'];
        $at = fn (float $time): int => max(0, (int) floor(($time - $stems['start']) / $stems['frame_seconds'] + 1e-6));
        $before = array_slice($instruments, $at($from - self::OUTRO_REFERENCE), max(1, $at($from) - $at($from - self::OUTRO_REFERENCE)));
        if ($before === []) {
            return null;
        }
        $talking = $speech === null ? PHP_INT_MAX : $at($speech);
        $end = $this->quietFrom($instruments, $this->median($before), $at($from), $talking, $stems['frame_seconds']);
        while ($end !== null && ($return = $this->dropoutReturn($instruments, $end, $talking, $stems['frame_seconds'])) !== null) {
            $end = $this->quietFrom($instruments, $this->median(array_slice($instruments, $return, 5)), $return, $talking, $stems['frame_seconds']);
        }

        return $end === null ? null : round($stems['start'] + $end * $stems['frame_seconds'], 3);
    }

    /**
     * The first frame from `$first` where the instruments have died away below `$level`.
     *
     * @param  list<float>  $instruments
     */
    private function quietFrom(array $instruments, float $level, int $first, int $talking, float $step): ?int
    {
        $frames = (int) round(self::OUTRO_GONE_FOR / $step);
        $pause = (int) round(self::PAUSE_SECONDS / $step);
        for ($index = $first; $index + min($frames, $pause) <= count($instruments); $index++) {
            $beforeTalking = $index < $talking && $talking - $index >= $pause;
            $length = $beforeTalking ? min($frames, $talking - $index) : $frames;
            $span = array_slice($instruments, $index, $length);
            $quiet = count(array_filter($span, static fn (float $db): bool => $db <= $level - self::OUTRO_GONE_BELOW));
            $needed = $beforeTalking || $index < $talking ? $length : (int) ceil(self::OUTRO_GONE_SHARE_UNDER_SPEECH * $length - 1e-9);
            if (count($span) === $length && $quiet >= $needed) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Where the music comes back, before the talking, from a muted stretch starting at `$end`: the
     * stream dropped out and the outro resumed (176320). Null when the quiet was the end.
     *
     * @param  list<float>  $instruments
     */
    private function dropoutReturn(array $instruments, int $end, int $talking, float $step): ?int
    {
        $held = (int) round(0.5 / $step);
        if (($instruments[$end] ?? 0.0) > self::DIGITAL_SILENCE_DB) {
            return null;
        }
        for ($index = $end + 1; $index + $held <= min($talking, count($instruments)); $index++) {
            if ($instruments[$index - 1] <= self::DIGITAL_SILENCE_DB
                && $instruments[$index] - $instruments[$index - 1] >= self::DROPOUT_RETURN_RISE
                && array_all(array_slice($instruments, $index, $held), static fn (float $db): bool => $db > self::DROPOUT_RETURN_DB)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Where a sudden noise breaks into the dying outro, after the last sung word: the instrument track
     * jumps {@see self::NOISE_JUMP} dB above its level over the half second before. A breath into the
     * microphone or a knock lands there, not in the voice track, so taking the voice out leaves it
     * (173622, 11-08: "both have non speech breath sounds"; 3926, 2922). Music coming back from a
     * muted stretch is not a noise (176320). The song ends before it.
     *
     * @param  array{start: float, frame_seconds: float, instruments_db: list<float>}  $stems
     */
    private function noiseAfterTheSinging(array $stems, float $lastSung, float $outroEnd): ?float
    {
        $instruments = $stems['instruments_db'];
        $step = $stems['frame_seconds'];
        $at = static fn (float $time): int => max(0, (int) floor(($time - $stems['start']) / $step + 1e-6));
        $before = (int) round(0.5 / $step);
        for ($index = max($at($lastSung) + $before, $before); $index < min($at($outroEnd), count($instruments)); $index++) {
            $level = $this->median(array_slice($instruments, $index - $before, $before));
            if ($level > self::DIGITAL_SILENCE_DB && $instruments[$index] - $level >= self::NOISE_JUMP) {
                return round($stems['start'] + $index * $step, 3);
            }
        }

        return null;
    }

    /**
     * Whether voice sounds, at the singing's level, between the last sung word and an end before the
     * talking: a breath or a first spoken word that the song would otherwise keep (173622, 175597,
     * 11-08). It is taken out with the rest of the voice after the last sung word.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>}  $stems
     */
    private function voiceAfterTheSinging(array $stems, float $lastSung, float $end, float $speech): bool
    {
        $at = static fn (float $time): int => max(0, (int) floor(($time - $stems['start']) / $stems['frame_seconds'] + 1e-6));
        $singing = array_slice($stems['voice_db'], 0, $at($speech));
        if ($singing === [] || $end <= $lastSung) {
            return false;
        }
        sort($singing);
        $level = $singing[(int) floor(0.9 * (count($singing) - 1))];

        return array_any(array_slice($stems['voice_db'], $at($lastSung), $at($end) - $at($lastSung)),
            static fn (float $db): bool => $db > $level - self::VOICE_QUIET_BELOW && $db > self::VOICE_QUIET_DB);
    }

    /**
     * Whether the recording itself cuts out at `$time`: within 0.3 s the
     * sound, voice and instruments together, reaches {@see self::RECORDING_CUT_REACHES_DB} dB, at least
     * {@see self::RECORDING_CUT_DROP} dB below its level over the second before.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>}  $stems
     */
    private function recordingCutAt(array $stems, float $time): bool
    {
        $index = (int) floor(($time - $stems['start']) / $stems['frame_seconds'] + 1e-6);
        $sound = static fn (int $frame): ?float => isset($stems['voice_db'][$frame], $stems['instruments_db'][$frame])
            ? 10 * log10(10 ** ($stems['voice_db'][$frame] / 10) + 10 ** ($stems['instruments_db'][$frame] / 10)) : null;
        $before = array_filter(array_map($sound, range(max(0, $index - 10), $index - 1)), static fn (?float $db): bool => $db !== null);
        $after = array_filter(array_map($sound, range($index, $index + 2)), static fn (?float $db): bool => $db !== null);
        if ($before === [] || $after === []) {
            return false;
        }

        return $this->median(array_values($before)) - min($after) >= self::RECORDING_CUT_DROP && min($after) <= self::RECORDING_CUT_REACHES_DB;
    }

    /** @param  list<float>  $levels */
    private function median(array $levels): float
    {
        sort($levels);

        return $levels[intdiv(count($levels), 2)];
    }
}
