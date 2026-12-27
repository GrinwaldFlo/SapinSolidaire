<?php

namespace App\Mail;

use App\Mail\Contracts\NotArchived;
use App\Models\Setting;
use App\Services\EmailCodes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 2FA code of a staff member. Encrypted in the queue and never archived, as it opens the account.
 */
class EmailCodeMail extends Mailable implements NotArchived, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.Setting::getSiteName().'] Votre code de connexion',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.email-code',
            text: 'emails.email-code-text',
            with: [
                'siteName' => Setting::getSiteName(),
                'validityMinutes' => EmailCodes::VALIDITY_MINUTES,
            ],
        );
    }
}
