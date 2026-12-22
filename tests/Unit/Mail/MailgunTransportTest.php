<?php

declare(strict_types=1);

namespace Tests\Unit\Mail;

use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tests and local mail never use Mailgun, so an incompatible package update would otherwise first
 * show as undelivered mail in production.
 */
class MailgunTransportTest extends TestCase
{
    #[Test]
    public function the_production_mailgun_mailer_can_be_built_from_the_services_config(): void
    {
        config([
            'services.mailgun.domain' => 'mail.example.test',
            'services.mailgun.secret' => 'test-secret',
            'services.mailgun.endpoint' => 'api.eu.mailgun.net',
        ]);

        $this->assertSame(
            'mailgun+https://api.eu.mailgun.net?domain=mail.example.test',
            (string) Mail::mailer('mailgun')->getSymfonyTransport(),
        );
    }
}
