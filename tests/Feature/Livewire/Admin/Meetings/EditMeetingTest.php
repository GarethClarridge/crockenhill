<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\Meetings;

use App\Enums\MeetingType;
use App\Livewire\Admin\Meetings\EditMeeting;
use App\Models\Meeting;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EditMeetingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->crockenhillAdmin()->create(['is_admin' => true]);
    }

    #[Test]
    public function it_relies_on_route_middleware_for_access_control(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $meeting = Meeting::factory()->create();

        $this->actingAs($user);

        // Route middleware (auth, verified, admin) enforces access at the HTTP layer.
        // AdminLivewireAuthorizationTest covers this. Direct component mount is unrestricted.
        Livewire::test(EditMeeting::class, ['meeting' => $meeting])
            ->assertOk();
    }

    #[Test]
    public function it_renders_successfully_for_admin(): void
    {
        $meeting = Meeting::factory()->create();
        $this->actingAs($this->admin);

        Livewire::test(EditMeeting::class, ['meeting' => $meeting])
            ->assertStatus(200)
            ->assertSee('Edit Meeting')
            ->assertSet('form.slug', $meeting->slug);
    }

    #[Test]
    public function it_can_update_a_meeting(): void
    {
        $meeting = Meeting::factory()->create(['slug' => 'old-slug', 'who' => 'Old Who']);
        $this->actingAs($this->admin);

        Log::shouldReceive('warning')
            ->once()
            ->with('Meeting updated by admin', \Mockery::on(function ($args) use ($meeting) {
                return $args['admin_id'] === $this->admin->id &&
                       $args['meeting_id'] === $meeting->id &&
                       $args['slug'] === 'new-slug';
            }));

        Livewire::test(EditMeeting::class, ['meeting' => $meeting])
            ->set('form.slug', 'new-slug')
            ->set('form.who', 'New Who')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('meetings', [
            'id' => $meeting->id,
            'slug' => 'new-slug',
            'who' => 'New Who',
        ]);
    }

    #[Test]
    public function it_validates_unique_slug_ignoring_self(): void
    {
        $meeting = Meeting::factory()->create(['slug' => 'original-slug']);
        $this->actingAs($this->admin);

        Livewire::test(EditMeeting::class, ['meeting' => $meeting])
            ->set('form.slug', 'original-slug')
            ->call('save')
            ->assertHasNoErrors();
    }

    #[Test]
    public function it_validates_unique_slug_against_others(): void
    {
        $meeting1 = Meeting::factory()->create(['slug' => 'slug-one']);
        $meeting2 = Meeting::factory()->create(['slug' => 'slug-two']);
        $this->actingAs($this->admin);

        Livewire::test(EditMeeting::class, ['meeting' => $meeting1])
            ->set('form.slug', 'slug-two')
            ->call('save')
            ->assertHasErrors(['form.slug' => 'unique']);
    }

    #[Test]
    public function edit_meeting_mounts_existing_values(): void
    {
        $this->actingAs($this->admin);

        $page = Page::factory()->create();
        $meeting = Meeting::factory()->create([
            'page_id' => $page->id,
            'slug' => 'evening-prayer',
            'type' => MeetingType::Occasional->value,
            'start_time' => '18:15:00',
            'end_time' => '19:45:00',
            'day' => 'Friday',
            'location' => 'Lower Hall',
            'who' => 'All Ages',
            'pictures' => true,
            'leaders_phone' => '0123400000',
            'leaders_email' => 'old@example.com',
        ]);

        Livewire::test(EditMeeting::class, ['meeting' => $meeting])
            ->assertSet('form.slug', 'evening-prayer')
            ->assertSet('form.type', MeetingType::Occasional->value)
            ->assertSet('form.startTime', '18:15')
            ->assertSet('form.endTime', '19:45')
            ->assertSet('form.day', 'Friday')
            ->assertSet('form.location', 'Lower Hall')
            ->assertSet('form.who', 'All Ages')
            ->assertSet('form.pictures', true)
            ->assertSet('form.leadersPhone', '0123400000')
            ->assertSet('form.leadersEmail', 'old@example.com')
            ->assertSet('form.pageId', $page->id);
    }

    #[Test]
    public function admin_can_update_meeting_from_edit_component(): void
    {
        $this->actingAs($this->admin);

        $oldPage = Page::factory()->create();
        $newPage = Page::factory()->create();
        $meeting = Meeting::factory()->create([
            'page_id' => $oldPage->id,
            'slug' => 'old-slug',
            'type' => MeetingType::Adults->value,
        ]);

        Livewire::test(EditMeeting::class, ['meeting' => $meeting])
            ->set('form.slug', 'new-slug')
            ->set('form.type', MeetingType::ChildrenAndYoungPeople->value)
            ->set('form.startTime', '17:00')
            ->set('form.endTime', '18:30')
            ->set('form.day', 'Saturday')
            ->set('form.location', 'Community Hall')
            ->set('form.who', 'Youth')
            ->set('form.pictures', false)
            ->set('form.leadersPhone', '0987654321')
            ->set('form.leadersEmail', 'new@example.com')
            ->set('form.pageId', $newPage->id)
            ->call('save')
            ->assertDispatched('notify', type: 'success', message: 'Meeting updated');

        $meeting->refresh();

        $this->assertSame('new-slug', $meeting->slug);
        $this->assertSame(MeetingType::ChildrenAndYoungPeople, $meeting->type);
        $this->assertSame('17:00', $meeting->start_time?->format('H:i'));
        $this->assertSame('18:30', $meeting->end_time?->format('H:i'));
        $this->assertSame('Saturday', $meeting->day);
        $this->assertSame('Community Hall', $meeting->location);
        $this->assertSame('Youth', $meeting->who);
        $this->assertFalse($meeting->pictures);
        $this->assertSame('0987654321', $meeting->leaders_phone);
        $this->assertSame('new@example.com', $meeting->leaders_email);
        $this->assertSame($newPage->id, $meeting->page_id);
    }
}
