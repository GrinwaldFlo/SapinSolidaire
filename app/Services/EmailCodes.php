<?php

namespace App\Services;

use App\Mail\EmailCodeMail;
use App\Models\SentMailLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Single-use 2FA codes sent by email. The hash of the last code is in the session: a code only works in the
 * browser that asked for it. Limits are per user, whatever the number of sessions.
 */
class EmailCodes
{
    public const VALIDITY_MINUTES = 10;

    /**
     * Wrong codes accepted before a new code is needed.
     */
    public const MAX_ATTEMPTS = 5;

    public const MAX_SENDS = 5;

    private const SENDS_PERIOD_MINUTES = 15;

    private const SESSION_KEY = 'auth.email_code';

    /**
     * Send a new code, the former one stops working.
     *
     * @return bool False when too many codes were sent, nothing is then sent
     */
    public function send(User $user): bool
    {
        if (RateLimiter::hit($this->limiterKey('sends', $user), self::SENDS_PERIOD_MINUTES * 60) > self::MAX_SENDS) {
            return false;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        session()->put(self::SESSION_KEY, [
            'user_id' => $user->getKey(),
            'hash' => $this->hash($user, $code),
            'expires_at' => now()->addMinutes(self::VALIDITY_MINUTES)->getTimestamp(),
        ]);
        RateLimiter::clear($this->limiterKey('attempts', $user));

        $mail = new EmailCodeMail($code);
        Mail::to($user->email)->queue($mail);
        SentMailLog::logQueuedMail($user->email, SentMailLog::PURPOSE_EMAIL_CODE, $mail);

        return true;
    }

    /**
     * Send a code during the login, then show the page asking for it.
     */
    public function sendForLogin(User $user): RedirectResponse
    {
        $response = redirect()->route('email-code.show');

        return $this->send($user) ? $response : $response->withErrors(['code' => self::tooManySendsMessage()]);
    }

    public static function tooManySendsMessage(): string
    {
        return __('Too many codes requested. Please wait :minutes minutes.', ['minutes' => self::SENDS_PERIOD_MINUTES]);
    }

    /**
     * Check the code, which is then used up.
     */
    public function verify(User $user, string $code): bool
    {
        $sent = session()->get(self::SESSION_KEY);

        if (! is_array($sent) || $sent['user_id'] !== $user->getKey() || $sent['expires_at'] <= now()->getTimestamp()) {
            return false;
        }

        // Counted before the check: simultaneous requests cannot try more codes
        if (RateLimiter::hit($this->limiterKey('attempts', $user), self::VALIDITY_MINUTES * 60) > self::MAX_ATTEMPTS) {
            return false;
        }

        // Codes are often pasted with spaces
        if (! hash_equals($sent['hash'], $this->hash($user, preg_replace('/\s+/', '', $code)))) {
            return false;
        }

        session()->forget(self::SESSION_KEY);
        RateLimiter::clear($this->limiterKey('attempts', $user));

        return true;
    }

    private function hash(User $user, string $code): string
    {
        return hash_hmac('sha256', $user->getKey().'|'.$code, (string) config('app.key'));
    }

    private function limiterKey(string $type, User $user): string
    {
        return "email-code-{$type}|{$user->getKey()}";
    }
}
