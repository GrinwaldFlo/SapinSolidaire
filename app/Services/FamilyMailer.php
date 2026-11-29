<?php

namespace App\Services;

use App\Models\AdminActionLog;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\SentMailLog;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

class FamilyMailer
{
    /**
     * Queue a mail to the family of a gift request and record it in the sent mail and admin action logs.
     */
    public function queueForRequest(GiftRequest $request, Mailable $mail, string $purpose): void
    {
        $this->queueForEmail($request->family->email, $mail, $purpose, $request->family, $request->id);
    }

    /**
     * Queue a mail to an email address (family known or not yet registered) and record it
     * in the sent mail and admin action logs.
     */
    public function queueForEmail(
        string $email,
        Mailable $mail,
        string $purpose,
        ?Family $family = null,
        ?string $giftRequestId = null,
    ): void {
        Mail::to($email)->queue($mail);

        SentMailLog::logQueuedMail(
            recipientEmail: $email,
            purpose: $purpose,
            mailable: $mail,
            sender: auth()->user()
        );

        $familyLabel = trim((string) $family?->full_name) !== '' ? $family->full_name : $email;

        AdminActionLog::record(
            AdminActionLog::ACTION_EMAIL_SENT,
            "E-mail envoyé ({$mail->envelope()->subject}) à {$email} (famille: {$familyLabel})",
            $family?->id,
            $giftRequestId,
        );
    }
}
