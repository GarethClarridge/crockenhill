<?php

declare(strict_types=1);

namespace App\Data;

/** The order-of-service email for one planned service, as plain text. */
final readonly class OrderOfServiceEmail
{
    public function __construct(public string $subject, public string $body) {}
}
