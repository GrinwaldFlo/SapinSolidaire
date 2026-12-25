<?php

namespace App\Services;

use App\Models\SentMailLog;
use App\Models\User;
use Closure;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * Queues an automatic alert to every administrator and records it in the sent mail log.
 */
class AdministratorMailer
{
    /**
     * @param  Closure(): Mailable  $makeMail  A new mail for each administrator
     */
    public function queueAlert(Closure $makeMail, string $purpose): void
    {
        foreach (User::admins()->pluck('email') as $email) {
            $mail = $makeMail();
            Mail::to($email)->queue($mail);
            SentMailLog::logQueuedMail(
                recipientEmail: $email,
                purpose: $purpose,
                mailable: $mail,
                senderLabel: 'Système'
            );
        }
    }
}
