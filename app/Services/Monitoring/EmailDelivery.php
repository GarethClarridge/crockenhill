<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Services\Monitoring\Checks\EmailDeliveryCheck;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

use function Sentry\captureException;

/**
 * Remembers that the mail service refuses the website's email, for {@see EmailDeliveryCheck} to show
 * without an email. The first refusal of an outage is logged and sent to Sentry; the next email accepted
 * ends it. A release does not: a check that went green would send no warning, and so never find email
 * still broken.
 *
 * Laravel announces a refused notification but not a refused `Mail::` message, so only notifications
 * (health, backup and account emails) are noticed.
 */
final class EmailDelivery
{
    public function recordFailure(NotificationFailed $event): void
    {
        $exception = $event->data['exception'] ?? null;

        if ($event->channel !== 'mail' || ! $exception instanceof TransportExceptionInterface) {
            return;
        }

        if ($this->refused()->raise()) {
            Log::error('An email was refused; the website may not be able to send any', [
                'notification' => $event->notification::class,
                'error' => $exception->getMessage(),
            ]);

            // Sentry sends its own email. The health check catches the refusal, so nothing else would report it.
            captureException($exception);
        }
    }

    public function recordSent(MessageSent $event): void
    {
        $this->refused()->lower();
    }

    public function isRefused(): bool
    {
        return $this->refused()->isRaised();
    }

    private function refused(): LastingFlag
    {
        return new LastingFlag('monitoring:email-refused');
    }
}
