<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Illuminate\Notifications\Notification;
use Spatie\Health\Notifications\Notifiable;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Receives the health warnings. `health:check` sends a warning before it stores its results, so a
 * refused email would fail the command and lose them. {@see EmailDelivery} has logged the refusal by
 * the time it is caught here; anything else that goes wrong still surfaces.
 */
final class HealthNotifiable extends Notifiable
{
    /** @param  Notification  $instance */
    public function notify($instance): void
    {
        try {
            parent::notify($instance);
        } catch (TransportExceptionInterface) {
        }
    }
}
