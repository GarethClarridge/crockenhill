<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Says that somebody has asked for members' access. Who it is stays on the admin page: the name is
 * whatever a stranger typed at sign-up.
 */
class MemberApprovalRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Somebody has asked for members' access");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.member-approval-requested');
    }
}
