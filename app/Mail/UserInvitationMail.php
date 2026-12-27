<?php

namespace App\Mail;

use App\Mail\Contracts\NotArchived;
use App\Models\Setting;
use App\Models\UserInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Invitation of a staff member. Encrypted in the queue: it holds the link creating the account.
 */
class UserInvitationMail extends Mailable implements NotArchived, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $invitationUrl,
        public string $adminName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.Setting::getSiteName().'] Invitation à rejoindre l\'équipe',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user-invitation',
            text: 'emails.user-invitation-text',
            with: [
                'siteName' => Setting::getSiteName(),
                'validityDays' => UserInvitation::VALIDITY_DAYS,
            ],
        );
    }
}
