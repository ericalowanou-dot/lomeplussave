<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Mail envoyé à un utilisateur après une décision de l'administration
 * (annonce approuvée / bloquée / à modifier, compte bloqué, certification…).
 * Volontairement non "ShouldQueue" : aucun worker de file ne tourne en production.
 */
class UserNotificationMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<int, string>  $items  Liste à puces (ex. titres d'annonces)
     */
    public function __construct(
        public string $subjectLine,
        public string $heading,
        public string $recipientName,
        public string $bodyText,
        public array $items = [],
        public ?string $reason = null,
        public ?string $reasonLabel = null,
        public ?string $actionUrl = null,
        public ?string $actionLabel = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.user-notification');
    }
}
