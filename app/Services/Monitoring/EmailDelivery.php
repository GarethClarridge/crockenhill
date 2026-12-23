<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Services\Monitoring\Checks\EmailDeliveryCheck;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Remembers since when the mail service has refused the website's email, for {@see EmailDeliveryCheck}
 * to show without an email. The first refusal of an outage is logged; the next email accepted ends it.
 * A release clears the cache, so an outage that outlasts one is noticed and logged again.
 */
final class EmailDelivery
{
    private const REFUSED_SINCE = 'monitoring:email-refused-since';

    public function recordFailure(NotificationFailed $event): void
    {
        $exception = $event->data['exception'] ?? null;

        if ($event->channel !== 'mail' || ! $exception instanceof TransportExceptionInterface) {
            return;
        }

        if (Cache::add(self::REFUSED_SINCE, now()->getTimestamp())) {
            Log::error('An email was refused; the website may not be able to send any', [
                'notification' => $event->notification::class,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function recordSent(MessageSent $event): void
    {
        Cache::forget(self::REFUSED_SINCE);
    }

    public function refusedSince(): ?Carbon
    {
        $timestamp = Cache::get(self::REFUSED_SINCE);

        return $timestamp === null ? null : Carbon::createFromTimestamp($timestamp);
    }
}
