<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** Locate the end of the handover without dropping an introduction to the passage. */
final class ReadingHandover
{
    /** Someone who reads or leads, by name. A sentence can open on a capital that is no name, and God is not a reader. */
    private const READER = '(?!(?:Let|We|You|Who|The|This|That|There|These|Here|It|What|Today|Our|My|God|Jesus|Christ|Lord)\\b)\\p{Lu}[\\p{L}\'-]*\\p{Ll}(?:\\s+\\p{Lu}[\\p{L}\'-]*\\p{Ll})?';

    private const LEAD = '(?i:(?:and|but|so|well|now|okay|right),?\\s+)*';

    /** "Thank you, Laurie.", or a bare "Thank you." once a reader has been invited. */
    private const THANKS = '/^'.self::LEAD.'(?i:thank you|thanks)(?i:\\s+(?:very|so) much)?(?:,?\\s+(?<reader>'.self::READER.'))?\\s*[.!]$/u';

    /** "I've asked Mark if he will come and bring that to us", "she's going to do that": who reads, not who preaches. */
    private const ARRANGES = '/\\b(?|(?i:ask(?:ed)?)\\s+(?<reader>'.self::READER.'|him|her|them)|(?<reader>'.self::READER.'|(?i:he|she|they))(?i:\'s|\\s+is|\\s+are|\\s+will)\\b)'
        .'(?:(?!\\bpreach).)*\\b(?i:read|reading|(?:do|bring|introduce)\\s+(?:that|it))\\b/u';

    /** "Well, we're going to have our Bible reading now." */
    private const ANNOUNCES = '/^'.self::LEAD.'(?i:let\'s|we\'re going to|we are going to|we\'ll|we will)\\s+(?i:have|hear)\\b.*\\b(?i:reading|read)\\b/u';

    /**
     * @param  list<array{start: float, end: float, text: string}>  $lines
     * @param  list<array<string, mixed>>  $audit
     */
    public function after(OutputEdgeEvidence $evidence, array $lines, array $audit, int $index, float $start): ?float
    {
        $placed = array_find($audit, static fn (array $a): bool => $a['span_index'] === $index && $a['edge'] === 'start');
        $original = (float) ($placed['original_time'] ?? $start);
        $levels = $evidence->levels();
        if ($levels === null || ! $evidence->sections()->contains(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading && (float) $section->start_time === $original)) {
            return null;
        }
        $opening = array_values(array_filter($lines, static fn (array $line): bool => $line['end'] > $start + EdgeTimings::CUE_BOUNDARY_TOLERANCE));
        $arranged = $this->afterArranging($levels, $opening);
        $entry = array_find($audit, static fn (array $a): bool => $a['span_index'] === $index && $a['edge'] === 'start' && EdgeReason::of($a) === EdgeReason::WordPause);
        if ($arranged !== null || $entry === null) {
            return $arranged;
        }
        $text = trim($lines[0]['text']);

        // A lead-in decode can collapse two responses into one. Use the local pause
        // and the rise into the reading, not the earlier decode's single Amen.
        // Sound must be heard before the pause: a start already past both Amens stays (1221). An Amen can be
        // faint (948's reaches 5 dB over the threshold), so any sound over it counts.
        $pause = $entry['chosen_pause'] ?? null;
        if ($pause !== null && DecodedWords::normalize($entry['word_before']['word'] ?? '') === 'amen'
            && preg_match('/\bamen[.!,\s]+amen[.!,\s]+(\S+)/iu', $text, $match)
            && DecodedWords::normalize($match[1]) === DecodedWords::normalize($entry['word_after']['word'] ?? '')
            && $pause['end'] > $start && $pause['end'] <= $original
            && ($quiet = $levels->firstQuiet($start, $pause['end'])) !== null
            && array_any($levels->between($start, $quiet['start']), static fn (array $sample): bool => $sample['rms'] >= $levels->threshold)) {
            return $levels->nextWordSoundStart($pause['end'], $original) ?? $pause['end'];
        }

        if (preg_match('/^Thank you,? (\p{L}+)\.\s+(?:I[\x27’]m|I am|I[\x27’]ve|We[\x27’]re)\b.*?\bread\b/iu', $text, $match)) {
            return $this->afterThanks($evidence, $levels, $entry, $start, $match[1]);
        }

        return null;
    }

    /**
     * The quiet before the reading, where its opening sentences only thank or invite a reader (K22): "I've asked Naomi to
     * come and do the Bible reading this morning. Thank you, Naomi." The reader then walks to the front, so the cut goes in
     * the last quiet before the next line. A sentence that also names the passage is kept whole, with all before it, and so
     * is a handover that runs straight on.
     *
     * @param  list<array{start: float, end: float, text: string}>  $lines
     */
    private function afterArranging(SoundLevels $levels, array $lines): ?float
    {
        $text = '';
        $handedOver = false;
        $end = null;
        $next = null;
        foreach ($lines as $i => $line) {
            $text = trim($text.' '.str_replace('’', "'", $line['text']));
            if (! preg_match('/[.!?]$/', $text)) {
                continue;
            }
            foreach (preg_split('/(?<=[.!?])\s+(?=\S)/u', $text) ?: [] as $sentence) {
                $arranges = preg_match(self::ARRANGES, $sentence, $match) === 1;
                if ($arranges && $this->saysMore(str_replace($match['reader'], '', $sentence))) {
                    return null;
                }
                $thanks = preg_match(self::THANKS, $sentence, $match) === 1 && ($handedOver || isset($match['reader']));
                if (! $arranges && ! $thanks && (preg_match(self::ANNOUNCES, $sentence) !== 1 || $this->saysMore($sentence))) {
                    break 2;
                }
                $handedOver = $handedOver || $arranges || $thanks;
            }
            $text = '';
            $end = $line['end'];
            $next = $lines[$i + 1]['start'] ?? null;
        }
        if (! $handedOver || $end === null || $next === null || $next - $end < EdgeTimings::OBSERVED_PAUSE) {
            return null;
        }

        $quiet = null;
        for ($from = $end; ($found = $levels->firstQuiet($from, $next)) !== null; $from = $found['end'] + 0.001) {
            $quiet = $found;
        }

        return $quiet === null ? null : max($quiet['start'], $quiet['end'] - EdgeTimings::FIRST_WORD_LEAD);
    }

    /** Whether a sentence, its reader's name taken out, says anything about the passage: John is also a book. */
    private function saysMore(string $sentence): bool
    {
        return preg_match('/\d|\b(?:chapters?|verses?|pages?|gospel|letter|prophet|book|which|because|about|'.EdgeTimings::BIBLE_BOOKS.')\b/iu', $sentence) === 1;
    }

    /** @param  array<string, mixed>  $entry */
    private function afterThanks(OutputEdgeEvidence $evidence, SoundLevels $levels, array $entry, float $start, string $name): ?float
    {
        try {
            $decoded = $evidence->decode($entry['window']);
        } catch (OutputEdgeTimingsMissing) {
            return null;
        }
        // This runs after edges are sent to review, so it moves a start only on times that can be trusted.
        if ($decoded['unusable'] ?? false) {
            return null;
        }
        $words = $decoded['spoken_words'];
        if (DecodedWords::normalize(implode(' ', array_column(array_slice($words, 0, 3), 'word'))) !== DecodedWords::normalize('thank you '.$name)) {
            return null;
        }
        $read = array_find($words, static fn (array $word): bool => DecodedWords::normalize($word['word']) === 'read');
        if ($read === null) {
            return null;
        }
        $heard = false;
        $quiet = null;
        foreach ($levels->between($start, $read['end']) as $sample) {
            if ($sample['rms'] >= $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE) {
                if ($quiet !== null && $sample['time'] - $quiet >= SoundLevels::SONG_END_QUIET_SECONDS) {
                    return ($quiet + $sample['time']) / 2;
                }
                $heard = true;
                $quiet = null;
            } elseif ($heard && $sample['rms'] < $levels->threshold && $sample['time'] >= $words[2]['end']) {
                $quiet ??= $sample['time'];
            }
        }

        return null;
    }
}
