<?php

namespace App\Mail;

use App\Models\CivicMove;
use App\Services\CivicMove\CivicMoveService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Asks the account's owner to confirm, or refuse, a civic identity move.
 * Sent at once, not queued: the link must not sit in a queue table.
 */
class CivicMoveConfirmMail extends Mailable
{
    public function __construct(public CivicMove $move, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm the move of your civic identity');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.civic.move-confirm', with: [
            'move' => $this->move,
            'url' => $this->url,
            'hours' => CivicMoveService::LINK_HOURS,
        ]);
    }
}
