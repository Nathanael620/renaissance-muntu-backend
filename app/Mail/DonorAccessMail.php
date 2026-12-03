<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DonorAccessMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $accessUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Votre lien d’accès à la transparence financière',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.donor-access',
            with: ['accessUrl' => $this->accessUrl],
        );
    }
}
