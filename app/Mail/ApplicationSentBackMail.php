<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells an applicant that a citizen sent their application back, and what
 * to update. $part is "photo" or "video".
 */
class ApplicationSentBackMail extends Mailable
{
    public function __construct(public string $part, public string $reason) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Martian Republic application was sent back');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.citizen.sent-back', with: ['part' => $this->part, 'reason' => $this->reason]);
    }
}
