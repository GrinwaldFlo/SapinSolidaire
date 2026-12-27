<?php

namespace App\Mail;

use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to the administrators when family addresses are accepted without being checked by Swiss Post.
 * Never put family data in it: only the cause of the failure.
 */
class AddressCheckUnavailableAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $reason,
        public string $failedAt,
        public int $intervalHours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.Setting::getSiteName().'] Alerte : adresses non vérifiées par la Poste',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.address-check-unavailable-alert',
            text: 'emails.address-check-unavailable-alert-text',
            with: ['siteName' => Setting::getSiteName()],
        );
    }
}
