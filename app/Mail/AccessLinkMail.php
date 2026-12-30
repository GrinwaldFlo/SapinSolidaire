<?php

namespace App\Mail;

use App\Models\Setting;
use App\Services\CustomText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccessLinkMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Customizable texts of the email (CustomText keys), replaced by the reminder email.
     */
    protected const SUBJECT_TEXT = CustomText::MAIL_ACCESS_LINK_SUBJECT;

    protected const INTRO_TEXT = CustomText::MAIL_ACCESS_LINK_INTRO;

    protected const CLOSING_TEXT = CustomText::MAIL_ACCESS_LINK_CLOSING;

    /**
     * What the link is for, in the sentence above the button.
     */
    protected const LINK_ACTION = 'continuer votre demande';

    /**
     * Create a new message instance.
     */
    public function __construct(
        public string $email,
        public string $token
    ) {}

    /**
     * Values of the placeholders of the customizable texts (name without braces => value).
     *
     * @return array<string, string>
     */
    protected function textReplacements(): array
    {
        return [];
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $replyTo = Setting::getReplyToEmail();

        return new Envelope(
            subject: CustomText::get(static::SUBJECT_TEXT, $this->textReplacements()),
            replyTo: $replyTo ? [$replyTo] : [],
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.access-link',
            text: 'emails.access-link-text',
            with: [
                'accessUrl' => url("/cadeau/{$this->token}"),
                'siteName' => Setting::getSiteName(),
                'introText' => CustomText::get(static::INTRO_TEXT, $this->textReplacements()),
                'closingText' => CustomText::get(static::CLOSING_TEXT, $this->textReplacements()),
                'linkAction' => static::LINK_ACTION,
                'footerText' => CustomText::get(CustomText::MAIL_FOOTER),
            ],
        );
    }
}
