<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

/** Times, reaches and words that more than one edge rule goes by. A constant only one rule reads stays with it. */
final class EdgeTimings
{
    /** Seconds within which an output edge counts as sitting on a cue's boundary. */
    public const CUE_BOUNDARY_TOLERANCE = 0.05;

    /**
     * An opening invitation or a reading's announcement (K19, T4): "do have your Bibles open at Luke
     * chapter 13", "Will you turn with me", "Deuteronomy chapter 24, verses 1-4". The singular "Bible"
     * is left out: a leader's handover names "the Bible reading" and is not the reading's.
     */
    public const OPENING_INVITATION = '/\\b(?:bibles|chapters?|verses?|turn\\s+(?:with|to|in)|open\\s+(?:at|to|your|with))\\b/iu';

    /** The Bible's books, as a regular-expression alternation. */
    public const BIBLE_BOOKS = 'genesis|exodus|leviticus|numbers|deuteronomy|joshua|judges|ruth|samuel|kings|chronicles|ezra|nehemiah|esther|job|psalms?|proverbs|ecclesiastes|song\\s+of\\s+(?:songs|solomon)|isaiah|jeremiah|lamentations|ezekiel|daniel|hosea|joel|amos|obadiah|jonah|micah|nahum|habakkuk|zephaniah|haggai|zechariah|malachi|matthew|mark|luke|john|acts|romans|corinthians|galatians|ephesians|philippians|colossians|thessalonians|timothy|titus|philemon|hebrews|james|peter|jude|revelation';

    /** A clause that is only a reference: "Psalm 85.", "2 Chronicles chapter 30.", "Hosea and chapter 8". */
    public const BARE_REFERENCE = '/^(?:\\d\\s+)?(?:'.self::BIBLE_BOOKS.')(?:\\s+(?:and|chapters?|verses?|to|\\d+))*[\\s,]*[.!?]?$/iu';

    /** Seconds from the cue boundary within which its edge word must be heard to anchor the cut. */
    public const ANCHOR_REACH = 2.0;

    /** Words of the cue's opening or closing run that must be heard in order to anchor the cut. */
    public const ANCHOR_RUN = 3;

    /**
     * How far past a song's end its outro may run before the rule gives up and the word pause
     * places the edge as for speech.
     */
    public const SONG_END_REACH = 30.0;

    /** A cue starting this close before a song's end can be the speech that ends it (1304's benediction). */
    public const SONG_END_LEAD = 0.5;

    /**
     * Seconds a spoken end keeps after its last word's decoded end. Decoded word ends run early:
     * 21 of the full pass's 22 endings ruled "word clipped" cut within 0.1 s of it, while no
     * ending with 0.2–0.5 s of tail was (operator listening, 2026-10-12).
     */
    public const SPOKEN_END_TAIL = 0.3;

    /**
     * Seconds past its decoded end a dropped sentence's last word may still sound (1023's "again",
     * 0.7 s). Sound running on longer is something else: the band playing in.
     */
    public const DROPPED_WORD_REACH = 1.0;

    /**
     * The quiet that shows the word dropped before a spoken start has stopped sounding, where the decode
     * heard a pause after it too: longer than a dip between syllables, shorter than 1302's 0.24 s.
     */
    public const DROPPED_WORD_QUIET = 0.15;

    /** How far a spoken end follows its last word's sound: every clipped end of the 22 December audit stopped within it. */
    public const LAST_WORD_REACH = 0.3;

    /**
     * The shortest and longest fade of a song's sound into the speech after it (operator,
     * 2026-10-07): the fade spans the gap from the last sung sound, within these bounds, and ends
     * at the cut. A longer outro plays on until its last seconds.
     */
    public const SONG_END_FADE_MIN = 1.5;

    /**
     * A decoded word longer than this is smeared over sound it was not said in (1108's "close"
     * over 7 s of outro, "Thank" over 10 s of silence); spoken words measured under 1.5 s.
     */
    public const LONGEST_HEARD_WORD = 1.5;

    /**
     * Words the classifier hears as speech come at speaking pace: every speech onset canary 12
     * misplaced began with two words under a second each ("May the", "That truly", "the
     * benediction"), while 1311 §4931's last sung line decoded as "was" (1.3 s) "a" "great" (1.8 s).
     */
    public const LONGEST_SPOKEN_WORD = 1.0;

    /**
     * The time a smeared opening word is taken to have been said in, each, before the first word
     * heard at speaking pace: 1250 §3131's "Marlene" before "is" (heard ≈1739.0, 10-29), 1326
     * §4134's "Well, I'm just" before "having" (ruled 610.13).
     */
    public const SMEARED_WORD_SECONDS = 0.33;

    /** A decode window margin before a word at least this long shows nothing was said there. */
    public const OBSERVED_GAP = 0.1;

    /**
     * A gap this long after a long word is observed whatever that word was: 1250 §4911's held
     * "all" before 6.9 s of outro. Shorter gaps after a smeared word are not (1304's "Music" ran
     * to 0.02 s before "In", 1108's "you" to 0.44 s before "Aled").
     */
    public const OBSERVED_PAUSE = 0.5;

    /** A start in a pause this long, with the sentence's first word after it, is at a sentence start: speakers do not pause so within one. */
    public const SENTENCE_START_LONG_PAUSE = 3.0;

    /** The quiet after an Amen that a start waits out: shorter ones sit inside speech. */
    public const AMEN_QUIET_SECONDS = 1.0;

    /** How far before its first heard word a start is cut, where nothing smeared the word's timing. */
    public const FIRST_WORD_LEAD = 0.5;

    /** How far a start may sit from a word's edge and still be taken as beside it. */
    public const SENTENCE_START_SLACK = 0.05;

    /** How far either side of the detected start the quiet before a first word is looked for. */
    public const FIRST_WORD_QUIET_REACH = 0.5;

    /**
     * Seconds of dead feed a spoken edge may sit in before it moves to the sound: a pause between
     * items is shorter (operator, 2026-10-15). 1023's sermon opened on 16 s of a muted feed.
     */
    public const DEAD_FEED_SECONDS = 2.0;
}
