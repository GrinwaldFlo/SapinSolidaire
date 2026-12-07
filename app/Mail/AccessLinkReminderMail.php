<?php

namespace App\Mail;

use App\Services\CustomText;

/**
 * Reminder sent to an email that requested an access link this season without registering:
 * same layout as the access link email, with its own customizable texts and the access link (valid 4 days from now).
 */
class AccessLinkReminderMail extends AccessLinkMail
{
    protected const SUBJECT_TEXT = CustomText::MAIL_ACCESS_LINK_REMINDER_SUBJECT;

    protected const INTRO_TEXT = CustomText::MAIL_ACCESS_LINK_REMINDER_INTRO;

    protected const CLOSING_TEXT = CustomText::MAIL_ACCESS_LINK_REMINDER_CLOSING;
}
