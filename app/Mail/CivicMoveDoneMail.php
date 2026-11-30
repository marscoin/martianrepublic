<?php

namespace App\Mail;

use App\Models\CivicMove;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CivicMoveDoneMail extends Mailable
{
    public function __construct(public CivicMove $move) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your civic identity has moved');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.civic.move-done', with: ['move' => $this->move]);
    }
}
