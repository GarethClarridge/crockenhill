<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TimingReferences;

require_once dirname(__DIR__, 2).'/scripts/ruled-endings/timings.php';

final class TimingReferencesTest extends TestCase
{
    #[Test]
    public function dated_config_lines_can_move_together_but_a_partial_match_is_refused(): void
    {
        $settings = [12 => 'seconds', 23 => 'lead'];
        $paths = [14 => 'a.seconds', 25 => 'a.lead', 26 => 'b.seconds'];
        self::assertSame(2, TimingReferences::configOffset($paths, $settings));
        $this->expectException(\RuntimeException::class);
        TimingReferences::configOffset($paths, [12 => 'seconds', 24 => 'lead']);
    }

    #[Test]
    public function it_separates_decoded_onset_search_from_tracing_an_active_voice(): void
    {
        $search = TimingReferences::experiment('SongEndOutro.PAUSE_TO_SPEECH', 'voice', '');
        $trace = TimingReferences::experiment('SongEndOutro.PAUSE_TO_SPEECH', 'whereTheVoiceCameBack', '');
        self::assertSame('OutroSearchCandidateTest', $search[1]);
        self::assertSame('OutroVoiceCandidateTest', $trace[1]);
        self::assertNotSame($search[0], $trace[0]);
        self::assertNull(TimingReferences::experiment('Other.UNKNOWN', 'unused', ''));
    }

    #[Test]
    public function it_preserves_signed_array_offsets_and_names_the_declaration(): void
    {
        $visitor = new TimingReferences('Song.php', [], true);
        $code = '<?php declare(strict_types=1); class Song { private const SLIDES = [-9.0, -7.0, 3]; }';
        (new NodeTraverser($visitor))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse($code));
        self::assertSame(['-9', '-7', '3'], array_column($visitor->uses, 1));
        self::assertSame(['Song.SLIDES'], array_unique(array_column($visitor->uses, 4)));
    }

    #[Test]
    public function arithmetic_distinguishes_edges_and_ignores_unrelated_numbers(): void
    {
        $file = 'SongEndSpokenWords.php';
        $early = TimingReferences::arithmetic($file, 'nearTalking', '|| $word[\'start\'] <= $decode[\'start\'] + ');
        $late = TimingReferences::arithmetic($file, 'nearTalking', '|| $word[\'end\'] >= $decode[\'end\'] - ');
        self::assertStringContainsString('start of a decode', $early[0]);
        self::assertStringContainsString('end of a decode', $late[0]);
        self::assertNull(TimingReferences::arithmetic($file, 'nearTalking', '$index + '));
        self::assertNull(TimingReferences::arithmetic('Other.php', 'nearTalking', '$talking + '));
        self::assertStringContainsString('isolated peak', TimingReferences::arithmetic('LeadingQuietAssessment.php', 'assess', 'if ($above >= ')[0]);
    }

    #[Test]
    public function config_groups_and_same_named_settings_are_traced_by_full_path(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $tree = $parser->parse(<<<'SOURCE'
<?php
return [
    'a' => ['seconds' => 5],
    'b' => ['seconds' => 7],
];
SOURCE);
        $paths = TimingReferences::keys($tree[0]->expr);
        self::assertSame([3 => 'media-processing.a.seconds', 4 => 'media-processing.b.seconds'], $paths);
        $visitor = new TimingReferences('Example.php', array_values($paths), false);
        (new NodeTraverser($visitor))->traverse($parser->parse("<?php config('media-processing.a'); config('media-processing.other.seconds');"));
        self::assertSame(['media-processing.a.seconds'], array_column($visitor->uses, 1));
        self::assertSame('config group', $visitor->uses[0][0]);
    }

    #[Test]
    public function it_separates_repeated_uses_and_resolves_aliases_and_defaults(): void
    {
        $code = <<<'SOURCE'
<?php
use Example\Word as W;
class Song {
    public function start() { return [self::LIMIT + self::LIMIT, W::LEAD, config('media-processing.song.limit', 0.5)]; }
}
SOURCE;
        $visitor = new TimingReferences('Song.php', ['media-processing.song.limit'], true);
        (new NodeTraverser(new NameResolver, $visitor))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse($code));
        self::assertSame(['Song.LIMIT', 'Song.LIMIT', 'Word.LEAD', 'media-processing.song.limit', '0.5'], array_column($visitor->uses, 1));
        self::assertCount(5, array_unique(array_column($visitor->uses, 5)));
        self::assertSame(['start'], array_unique(array_column($visitor->uses, 4)));
    }
}
