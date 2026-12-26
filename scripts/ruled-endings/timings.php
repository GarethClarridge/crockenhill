<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/**
 * Emit one row per reference, including multiple uses on the same line. The wider numeric
 * sweep deliberately includes non-durations for triage. Absence of a static reference
 * does not establish that a constant is unused.
 */
final class TimingReferences extends NodeVisitorAbstract
{
    private string $owner = '';

    private string $method = '';

    /** @var list<array{string, string, string, int, string, string}> */
    public array $uses = [];

    /** @param list<string> $configKeys */
    public function __construct(private string $path, private array $configKeys, private bool $sweep) {}

    /** @return array<int, string> Full configuration paths indexed by declaration line. */
    public static function keys(Node\Expr\Array_ $array, string $prefix = 'media-processing'): array
    {
        $paths = [];
        foreach ($array->items as $item) {
            if (! $item->key instanceof Node\Scalar\String_) {
                continue;
            }
            $key = $prefix.'.'.$item->key->value;
            if ($item->value instanceof Node\Expr\Array_) {
                $paths += self::keys($item->value, $key);
            } else {
                $paths[$item->getStartLine()] = $key;
            }
        }

        return $paths;
    }

    /**
     * Locate the dated settings as a block. A new setting above them can shift
     * every line equally. A partial or ambiguous match still needs inspection.
     *
     * @param  array<int,string>  $paths
     * @param  array<int,string>  $settings
     */
    public static function configOffset(array $paths, array $settings): int
    {
        $matches = [];
        $first = array_key_first($settings);
        foreach ($paths as $line => $key) {
            $offset = $line - $first;
            if (array_all($settings, static fn (string $name, int $at): bool => str_ends_with($paths[$at + $offset] ?? '', '.'.$name))) {
                $matches[] = $offset;
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException('Stale or ambiguous timing inventory. Verify the configuration paths.');
        }

        return $matches[0];
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\DeclareItem) {
            return NodeTraverser::DONT_TRAVERSE_CHILDREN;
        }
        if ($node instanceof Node\Const_) {
            $this->method = $this->owner.'.'.$node->name->name;
        }
        if ($this->sweep && $node instanceof Node\Expr\UnaryMinus
            && ($node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_)) {
            $this->add($node, 'numeric', (string) -$node->expr->value);

            return NodeTraverser::DONT_TRAVERSE_CHILDREN;
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->owner = $node->name?->name ?? '';
        }
        if ($node instanceof Node\Stmt\ClassMethod) {
            $this->method = $node->name->name;
        }
        if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier && $node->name->name !== 'class') {
            $class = $node->class->getLast();
            $owner = in_array($class, ['self', 'static'], true) ? $this->owner : $class;
            $this->add($node, 'reference', $owner.'.'.$node->name->name);
        }
        if ($node instanceof Node\Scalar\String_ && str_starts_with($node->value, 'media-processing.')) {
            foreach ($this->configKeys as $key) {
                if ($key === $node->value || str_starts_with($key, $node->value.'.')) {
                    $this->add($node, $key === $node->value ? 'config' : 'config group', $key);
                }
            }
        }
        if ($node instanceof Node\Expr\MethodCall && $this->owner === 'ServiceTranscriptCoverageScreen'
            && $node->name instanceof Node\Identifier && $node->name->name === 'config'
            && ($node->args[0]->value ?? null) instanceof Node\Scalar\String_) {
            $key = 'media-processing.service_structure.coverage_screen.'.$node->args[0]->value->value;
            if (in_array($key, $this->configKeys, true)) {
                $this->add($node, 'config helper', $key);
            }
        }
        if ($this->sweep && ($node instanceof Node\Scalar\Float_ || $node instanceof Node\Scalar\Int_)) {
            $this->add($node, 'numeric', (string) $node->value);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Const_) {
            $this->method = '';
        }

        return null;
    }

    /**
     * Purpose at the point of use. A test identifies an experiment, not a verdict.
     *
     * @return array{string, string}|null
     */
    public static function experiment(string $name, string $method, string $line): ?array
    {
        return match ($name) {
            'SongMusicEdit.ROOM_NOISE_PREFERENCE' => ['Choose between otherwise acceptable endings after measured decay (E40)', 'SongMusicEditTest'],
            'SongEndVoiceRun.QUIET_DB' => ['Track continuous voice frames on the separated audio', 'OutroVoiceCandidateTest'],
            'SongMusicEdges.LEAD', 'SongMusicEdges.TAIL' => ['Apply an editorial margin after locating the musical boundary', 'SongMusicEditTest'],
            'SongEndOutro.PAUSE_TO_SPEECH' => $method === 'voice'
                ? ['Search around a decoded onset for the first active voice frame', 'OutroSearchCandidateTest']
                : ['Trace the beginning of a voice already active at the estimate', 'OutroVoiceCandidateTest'],
            'SongEndOutro.TALKING_BEFORE_REMOVAL' => ['Find earlier speech still audible before voice suppression', 'OutroVoiceCandidateTest'],
            'SongEndOutro.BREATH_BEFORE' => ['Check for a breath preceding the returning speaker', 'OutroVoiceCandidateTest'],
            'SongEndSpeechOnset.SLIDES', 'SongEndSpeechOnset.SLIDE_SECONDS' => ['Provide overlapping word observations around a possible handover', 'EdgeEvidenceProbeTest'],
            'SmearedStart.SAME_SPEECH' => ['Attribute the acoustic onset to the decoded opening phrase', 'SpokenStartCandidateTest'],
            'SmearedStart.PAUSE' => [match (true) {
                $method === 'sounds' => 'Separate consecutive runs of sound',
                str_contains($line, '$floor') => 'Require quiet before a proposed opening',
                default => 'Decide if a faint preceding sound belongs to another speaker',
            }, 'SpokenStartCandidateTest'],
            'SmearedStart.REACH' => ['Bound the search for the first sounding phrase after a cut', 'SpokenStartCandidateTest'],
            'EdgeTimings.LAST_WORD_REACH' => match (true) {
                $method === 'after' => ['Check the final word against following speech and silence', 'SpokenEndCandidateTest'],
                str_contains($line, '$upAtStart') => ['Check for the preceding song still sounding at a speech opening', ''],
                default => ['Find a quiet separation around a recorded join', ''],
            },
            'SustainedNotesTrack.LONGEST_REST' => [$method === 'follow'
                ? 'Distinguish an internal rest from the end of the music'
                : 'Check whether hum immediately precedes an opening chord', 'MusicalBoundaryCandidateTest'],
            'SustainedNotesTrack.LONGEST_BREAK' => ['Distinguish a break in one sustained pitch from its decay', 'MusicalBoundaryCandidateTest'],
            'SongMusicEdges.BETWEEN_SONGS' => ['Attribute music to the correct neighbouring lyric sequence', 'SongOwnershipCandidateTest'],
            'SongMusicEdges.MISSED_INTRODUCTION', 'SongMusicEdges.KEPT_WAIT', 'SongMusicEdges.KEPT_TALKING' => ['Locate the first musical attack separately from the edit lead', 'MusicalBoundaryCandidateTest'],
            'SongMusicEdges.MISSED_ENDING', 'SongMusicEdges.KEPT_SILENCE', 'SongMusicEdges.LONGEST_OUTRO' => ['Locate final musical decay separately from retained quiet', 'MusicalBoundaryCandidateTest'],
            default => null,
        };
    }

    /** @return array{string, string}|null */
    public static function arithmetic(string $file, string $method, string $prefix): ?array
    {
        $before = rtrim($prefix);
        $event = match ([$file, $method]) {
            ['SongEndSpokenWords.php', 'inLastRun'] => match (true) {
                str_ends_with($before, "['frame_seconds'] /") => 'Allow for uncertainty at the edge of a sampled voice frame',
                str_ends_with($before, "['start'] -") && str_contains($before, '$cue') => 'Include a non-lyric cue ending just before the final voice run',
                str_ends_with($before, "['speech'] +") => 'Associate a following non-lyric cue with the suspected speaker',
                str_ends_with($before, "['start'] -") => 'Exclude decodes ending before the voice run',
                str_ends_with($before, "['end'] +") => 'Exclude decodes beginning after the voice run',
                str_ends_with($before, "['end']) /") => 'Locate the centre of a decoded word',
                default => null,
            },
            ['SongEndSpokenWords.php', 'nearTalking'] => match (true) {
                str_ends_with($before, "['start'] <") => 'Reject implausibly short decoded words',
                str_ends_with($before, "['start'] +") => 'Reject words clipped by the start of a decode',
                str_ends_with($before, "['end'] -") => 'Reject words clipped by the end of a decode',
                str_ends_with($before, '$talking -') => 'Include words beginning before the estimated handover',
                str_ends_with($before, '$talking +') => 'Limit how late speech can corroborate the handover',
                str_ends_with($before, '$talking + 1.0 -') => 'Exclude the final margin of the handover window',
                str_ends_with($before, '$talking - 0.5 -') => 'Tolerate rounding at the early handover boundary',
                str_ends_with($before, "['start']) <") => 'Detect several words assigned nearly identical starts',
                default => null,
            },
            ['LeadingQuietAssessment.php', 'assess'] => match (true) {
                str_ends_with($before, 'count($levels) <') => 'Require enough samples to estimate the speech level',
                str_ends_with($before, 'floor(') => 'Estimate speech loudness from the level distribution',
                str_ends_with($before, '$i +') => 'Choose the observation window for sustained sound',
                str_ends_with($before, '$above >=') => 'Distinguish sustained sound from an isolated peak',
                default => null,
            },
            default => null,
        };

        return $event === null ? null : [$event, ''];
    }

    private function add(Node $node, string $kind, string $name): void
    {
        $this->uses[] = [$kind, $name, $this->path, $node->getStartLine(), $this->method, (string) $node->getStartFilePos()];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

chdir(dirname(__DIR__, 2));
$parser = (new ParserFactory)->createForNewestSupportedVersion();
$statements = $parser->parse(file_get_contents('config/media-processing.php'));
$paths = TimingReferences::keys(end($statements)->expr);
$rules = [];
$config = [];
$settings = [];
foreach (['TIMINGS', 'EXTENDED-TIMINGS'] as $list) {
    $file = fopen("docs/plans/OUTPUT-EDGE-{$list}-2026-12-25.csv", 'r');
    $headers = fgetcsv($file, escape: '');
    while (($values = fgetcsv($file, escape: '')) !== false) {
        $row = array_combine($headers, $values);
        if (($row['kind'] ?? '') === 'config default') {
            $settings[(int) $row['line']] = $row;
        } else {
            $key = $row['rule'] ?? pathinfo($row['path'], PATHINFO_FILENAME).'.'.$row['name'];
            $rules[$key] = $row['proposed_check'] ?? $row['proposed check'];
        }
    }
    fclose($file);
}

$offset = TimingReferences::configOffset($paths, array_map(static fn (array $row): string => $row['name'], $settings));
foreach ($settings as $line => $setting) {
    $config[$paths[$line + $offset]] = $setting['proposed check'];
}

$seen = [];
fputcsv(STDOUT, ['kind', 'symbol_or_literal', 'file', 'line', 'method_or_declaration', 'offset', 'disposition', 'check', 'expression_line', 'event', 'related_experiment'], escape: '');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('app')) as $file) {
    $path = $file->getPathname();
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $sweep = preg_match('~^app/Services/(ChurchService|Media/(Audio|Video)|Sermon)/~', $path) === 1;
    $sweep = $sweep || preg_match('~^app/Jobs/(Extract|Trim|PrepareSection|TranscribeOutput)~', $path) === 1;
    $code = file_get_contents($path);
    $lines = explode("\n", $code);
    $lineOffsets = [1 => 0];
    foreach ($lines as $index => $text) {
        $lineOffsets[$index + 2] = $lineOffsets[$index + 1] + strlen($text) + 1;
    }
    $visitor = new TimingReferences($path, array_keys($config), $sweep);
    (new NodeTraverser(new NameResolver, $visitor))->traverse($parser->parse($code));
    foreach ($visitor->uses as $use) {
        [$kind, $name, , $line] = $use;
        $key = $name;
        $check = $config[$key] ?? $rules[$key] ?? null;
        if ($check === null && ! $sweep) {
            continue;
        }
        $seen[$key] = true;
        $source = trim($lines[$line - 1]);
        $experiment = $kind === 'numeric' && $use[4] !== 'SongEndSpeechOnset.SLIDES'
            ? TimingReferences::arithmetic(basename($path), $use[4], substr($lines[$line - 1], 0, (int) $use[5] - $lineOffsets[$line]))
            : TimingReferences::experiment($kind === 'numeric' ? $use[4] : $name, $use[4], $source);
        $disposition = ! empty($experiment[1]) ? 'related experiment only' : ($check === null && $experiment === null ? 'triage' : 'pending validation');
        fputcsv(STDOUT, [...$use, $disposition, $check, $source, ...($experiment ?? ['', ''])], escape: '');
    }
}
foreach (array_diff_key($rules + $config, $seen) as $key => $check) {
    fputcsv(STDOUT, ['unresolved', $key, '', '', '', '', 'trace manually', $check, '', '', ''], escape: '');
}
