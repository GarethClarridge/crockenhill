<?php

declare(strict_types=1);

namespace Tests\Feature\DataIntegrity;

use App\Models\SongScriptureReference;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SongScriptureReferenceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_passage_is_held_once_by_hand_and_once_as_a_suggestion(): void
    {
        $row = SongScriptureReference::factory()->create();
        SongScriptureReference::factory()->suggested()->create(['song_id' => $row->song_id]);

        $this->expectException(UniqueConstraintViolationException::class);
        SongScriptureReference::factory()->create(['song_id' => $row->song_id]);
    }

    #[Test]
    public function removing_a_song_for_good_removes_its_passages_but_hiding_it_does_not(): void
    {
        $row = SongScriptureReference::factory()->create();

        $row->song->delete();
        $this->assertModelExists($row);

        $row->song->forceDelete();
        $this->assertModelMissing($row);
    }
}
