<?php

declare(strict_types=1);

namespace Tests\Unit;

use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RefusingWritesAdapter;
use RuntimeException;
use Tests\Support\FrozenEdgeReads;

require_once dirname(__DIR__, 2).'/scripts/ruled-endings/ReadOnlyDisks.php';

final class FrozenEdgeReadsTest extends TestCase
{
    #[Test]
    public function repeated_reads_and_streams_share_one_copy_and_writes_stay_forbidden(): void
    {
        $snapshot = new FrozenEdgeReads;
        $inner = $this->createMock(FilesystemAdapter::class);
        $inner->expects(self::once())->method('read')->with('evidence')->willReturn('banked');
        $inner->expects(self::never())->method('write');
        $disk = new RefusingWritesAdapter($inner, 'local', $snapshot->read(...));
        self::assertSame('banked', $disk->read('evidence'));
        self::assertSame('banked', stream_get_contents($disk->readStream('evidence')));
        self::assertSame('other', $snapshot->read('elsewhere', 'evidence', static fn (): string => 'other'));
        self::assertCount(2, $snapshot->manifest());
        self::assertContains(hash('sha256', 'banked'), $snapshot->manifest());
        $this->expectException(RuntimeException::class);
        $disk->write('evidence', 'changed', new Config);
    }

    #[Test]
    public function a_missing_read_cannot_become_available_to_a_later_candidate(): void
    {
        $snapshot = new FrozenEdgeReads;
        $error = new RuntimeException('missing');
        try {
            $snapshot->read('local', 'x', static fn (): never => throw $error);
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame([null], array_values($snapshot->manifest()));
        $this->expectExceptionMessage('missing');
        $snapshot->read('local', 'x', static fn (): string => 'new');
    }
}
