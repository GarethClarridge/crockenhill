<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use App\Models\ProjectorCalendarSlot;
use App\Services\Calendar\CalendarService;
use Illuminate\Http\Response;

/**
 * Upcoming meeting dates for the projector notices player (GarethClarridge/cbc-notices).
 *
 * The player runs from files on the projector PC, so it loads this with a plain
 * script tag rather than fetch(): a script needs no CORS, only a
 * Cross-Origin-Resource-Policy that lets another origin embed it. The response
 * is therefore JavaScript that assigns `window.CBC_CALENDAR`, not JSON.
 *
 * Times are the wall-clock times shown on the website (the calendar's own
 * Europe/London times), written without an offset.
 */
class NoticesCalendarController extends Controller
{
    private const int MONTHS_AHEAD = 6;

    public function __construct(
        private readonly CalendarService $calendarService,
    ) {}

    public function __invoke(): Response
    {
        $from = now()->startOfDay();
        $until = now()->addMonths(self::MONTHS_AHEAD);
        $meetings = [];

        foreach ($this->calendarService->getCategorizedEventsBetween($from, $until) as $event) {
            if ($event->meeting_slug !== null) {
                $meetings[$event->meeting_slug][] = $this->calendarTimes($event);
            }
        }

        $projectorSlots = ProjectorCalendarSlot::query()
            ->whereBetween('start_datetime', [$from, $until])
            ->orderBy('start_datetime')
            ->get();

        foreach ($projectorSlots as $slot) {
            $meetings[$slot->notice_slug][] = $this->calendarTimes($slot);
        }

        $payload = [
            'generated' => now()->toIso8601String(),
            // An object even when empty, so the player can always look a slug up.
            'meetings' => (object) $meetings,
        ];

        $json = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES,
        );

        return response('window.CBC_CALENDAR = '.$json.";\n", 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=900',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    /**
     * @return array{start: string, end: string}
     */
    private function calendarTimes(CalendarEvent|ProjectorCalendarSlot $event): array
    {
        return [
            'start' => $event->start_datetime->format('Y-m-d\TH:i'),
            'end' => $event->end_datetime->format('Y-m-d\TH:i'),
        ];
    }
}
