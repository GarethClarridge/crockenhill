<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * An open admin page keeps talking to Livewire's own address, which is not behind the admin routes.
 * These tests post to it as a browser does, because `Livewire::test()` skips route middleware.
 */
class OpenAdminPageBoundaryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_admin_can_keep_using_an_open_page(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();

        $this->refreshPage($this->openMeetingsPage($admin))->assertOk();
    }

    #[Test]
    public function an_open_page_stops_answering_when_admin_access_is_removed(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $snapshot = $this->openMeetingsPage($admin);

        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->refreshPage($snapshot)->assertForbidden();
    }

    #[Test]
    public function an_open_page_stops_answering_an_admin_with_an_unverified_address(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $snapshot = $this->openMeetingsPage($admin);

        $admin->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($admin->refresh());

        $this->refreshPage($snapshot)->assertForbidden();
    }

    private function openMeetingsPage(User $admin): string
    {
        $page = $this->actingAs($admin)->get(route('admin.meetings.index'))->assertOk();

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshots = array_map(html_entity_decode(...), $matches[1]);
        $meetings = array_values(array_filter($snapshots, fn (string $snapshot): bool => str_contains($snapshot, 'meetings')));
        $this->assertNotSame([], $meetings, 'The meetings page has no Livewire component.');

        return $meetings[0];
    }

    /** @return TestResponse<Response> */
    private function refreshPage(string $snapshot): TestResponse
    {
        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) [],
                'calls' => [['method' => '$refresh', 'params' => [], 'path' => '']],
            ]],
        ]);
    }
}
