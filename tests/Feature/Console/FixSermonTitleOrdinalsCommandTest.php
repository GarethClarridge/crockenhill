<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\SermonPublicationState;
use App\Enums\SermonTitleProvenance;
use App\Enums\TalkType;
use App\Models\Sermon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FixSermonTitleOrdinalsCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_reports_without_writing_by_default(): void
    {
        $sermon = Sermon::factory()->create(['title' => 'Sunday 28Th June']);

        $this->artisan('sermons:fix-title-ordinals')
            ->expectsOutputToContain('Sunday 28th June')
            ->expectsOutputToContain('Would rename 1 sermon(s) and talk(s).')
            ->assertExitCode(0);

        $this->assertSame('Sunday 28Th June', $sermon->fresh()?->title);
    }

    #[Test]
    public function it_repairs_sermons_and_talks_with_apply_leaving_slug_and_provenance(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'Sunday 28Th June',
            'slug' => 'sunday-28th-june',
            'title_provenance' => SermonTitleProvenance::Generated,
        ]);
        $talk = Sermon::factory()->create([
            'title' => 'The 1St Christmas',
            'content_type' => TalkType::ChildrensTalk,
            'publication_state' => SermonPublicationState::Quarantined,
        ]);

        $this->artisan('sermons:fix-title-ordinals', ['--apply' => true])
            ->expectsOutputToContain('Renamed 2 sermon(s) and talk(s).')
            ->assertExitCode(0);

        $sermon->refresh();
        $this->assertSame('Sunday 28th June', $sermon->title);
        $this->assertSame('sunday-28th-june', $sermon->slug);
        $this->assertSame(SermonTitleProvenance::Generated, $sermon->title_provenance);
        $this->assertSame('The 1st Christmas', $talk->fresh()?->title);
    }

    #[Test]
    public function it_saves_only_changed_rows_and_a_second_apply_saves_nothing(): void
    {
        $mangled = Sermon::factory()->create(['title' => 'Sunday 3Rd May']);
        $clean = Sermon::factory()->create([
            'title' => 'Psalm 100 on the 2nd Sunday',
            'updated_at' => now()->subYear(),
        ]);
        $cleanUpdatedAt = $clean->fresh()?->updated_at?->toDateTimeString();

        $updated = [];
        Event::listen('eloquent.updated: '.Sermon::class, function (Sermon $sermon) use (&$updated): void {
            $updated[] = $sermon->id;
        });

        $this->artisan('sermons:fix-title-ordinals', ['--apply' => true])
            ->assertExitCode(0);

        $this->assertSame([$mangled->id], $updated);
        $this->assertSame($cleanUpdatedAt, $clean->fresh()?->updated_at?->toDateTimeString());

        $this->artisan('sermons:fix-title-ordinals', ['--apply' => true])
            ->expectsOutputToContain('No sermon or talk titles need changing.')
            ->assertExitCode(0);

        $this->assertSame([$mangled->id], $updated);
    }

    #[Test]
    public function it_can_be_limited_to_specific_sermons(): void
    {
        $targeted = Sermon::factory()->create(['title' => 'Sunday 28Th June']);
        $untouched = Sermon::factory()->create(['title' => 'Sunday 21St June']);

        $this->artisan('sermons:fix-title-ordinals', [
            '--sermon' => [(string) $targeted->id],
            '--apply' => true,
        ])->assertExitCode(0);

        $this->assertSame('Sunday 28th June', $targeted->fresh()?->title);
        $this->assertSame('Sunday 21St June', $untouched->fresh()?->title);
    }
}
