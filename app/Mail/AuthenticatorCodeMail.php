<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The code that confirms the account's mailbox before a first authenticator
 * is added. Sent at once, not queued: the code must not sit in a queue table.
 */
class AuthenticatorCodeMail extends Mailable
{
    public function __construct(public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your code to add an authenticator');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.twofa-code', with: ['code' => $this->code, 'minutes' => $this->minutes]);
    }
}
