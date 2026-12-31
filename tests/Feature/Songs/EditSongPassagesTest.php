<?php

declare(strict_types=1);

namespace Tests\Feature\Songs;

use App\Enums\SongScriptureSource;
use App\Livewire\Admin\ChurchServices\ShowSong;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EditSongPassagesTest extends TestCase
{
    use RefreshDatabase;

    private Song $song;

    protected function setUp(): void
    {
        parent::setUp();

        $this->song = Song::factory()->create();
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
    }

    #[Test]
    public function passages_are_added_by_hand_once_each(): void
    {
        Livewire::test(ShowSong::class, ['song' => $this->song])
            ->assertSee('No passages linked yet.')
            ->set('newPassages', 'ps 23; John 10:11-18')
            ->call('addPassages')
            ->assertHasNoErrors()
            ->assertSet('newPassages', '')
            ->assertSeeInOrder(['Psalm 23', 'John 10:11-18'])
            ->set('newPassages', 'Psalm 23:1-6')
            ->call('addPassages')
            ->assertHasNoErrors();

        $this->assertSame(
            [['Psalm 23', SongScriptureSource::Curated], ['John 10:11-18', SongScriptureSource::Curated]],
            $this->song->scriptureReferences()->orderBy('id')->get()->map(fn ($row): array => [$row->reference, $row->source])->all(),
        );
    }

    #[Test]
    public function text_that_is_not_wholly_passages_adds_nothing(): void
    {
        $component = Livewire::test(ShowSong::class, ['song' => $this->song]);

        foreach (['', 'Psalm 151', 'Acts', 'Psalm 23; nonsense 4'] as $text) {
            $component->set('newPassages', $text)
                ->call('addPassages')
                ->assertHasErrors('newPassages')
                ->assertSet('newPassages', $text);
        }

        $this->assertDatabaseCount('song_scripture_references', 0);
    }

    #[Test]
    public function a_suggestion_can_be_accepted_and_removing_the_passage_removes_both(): void
    {
        $suggestion = SongScriptureReference::factory()->suggested(0.72)->create(['song_id' => $this->song->id]);

        $component = Livewire::test(ShowSong::class, ['song' => $this->song])
            ->assertSee('Suggested by AI')
            ->assertSee('Members cannot see these.')
            ->assertSee('0.72')
            ->call('acceptPassage', $suggestion->id)
            ->assertDontSee('Suggested by AI');

        $curated = $this->song->scriptureReferences()->where('source', SongScriptureSource::Curated)->sole();
        $this->assertSame('Psalm 23', $curated->reference);
        $this->assertNull($curated->confidence);

        $component->call('removePassage', $curated->id)->assertSee('No passages linked yet.')->assertDontSee('Suggested by AI');
        $this->assertDatabaseCount('song_scripture_references', 0);

        // Already gone, as from a second open page.
        $component->call('removePassage', $curated->id)->assertOk();
        $component->call('acceptPassage', $suggestion->id)->assertOk();
        $this->assertDatabaseCount('song_scripture_references', 0);
    }

    #[Test]
    public function another_songs_passages_cannot_be_changed_from_this_page(): void
    {
        $other = SongScriptureReference::factory()->suggested()->create();

        Livewire::test(ShowSong::class, ['song' => $this->song])
            ->call('removePassage', $other->id)
            ->call('acceptPassage', $other->id);

        $this->assertDatabaseCount('song_scripture_references', 1);
    }

    #[Test]
    public function losing_admin_access_stops_every_change(): void
    {
        $row = SongScriptureReference::factory()->suggested()->create(['song_id' => $this->song->id]);

        foreach ([['addPassages'], ['acceptPassage', $row->id], ['removePassage', $row->id]] as $call) {
            $this->actingAs(User::factory()->crockenhillAdmin()->create());
            $component = Livewire::test(ShowSong::class, ['song' => $this->song])->set('newPassages', 'Romans 8');

            $this->actingAs(User::factory()->create(['is_admin' => false]));
            $component->call(...$call)->assertForbidden();
        }

        $this->assertDatabaseCount('song_scripture_references', 1);
    }
}
