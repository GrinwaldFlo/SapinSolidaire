<?php

namespace App\Services;

use App\Mail\UserInvitationMail;
use App\Models\AdminActionLog;
use App\Models\SentMailLog;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Staff accounts are only created from an invitation sent by an admin.
 */
class UserInvitationService
{
    /**
     * @param  array<int, string>  $roles  Role constants
     */
    public function invite(string $email, array $roles, User $admin): UserInvitation
    {
        $invitation = new UserInvitation(['email' => $email, 'roles' => array_values($roles)]);
        $this->send($invitation, $admin);

        return $invitation;
    }

    /**
     * Send the invitation with a new link: the former one stops working.
     */
    public function send(UserInvitation $invitation, User $admin): void
    {
        $token = $invitation->renewToken();
        $invitation->invitedBy()->associate($admin);
        $invitation->save();

        $mail = new UserInvitationMail(route('invitation.show', $token), $admin->name);
        Mail::to($invitation->email)->queue($mail);

        SentMailLog::logQueuedMail($invitation->email, SentMailLog::PURPOSE_USER_INVITATION, $mail, $admin);
        $this->log('Invitation envoyée', $invitation);
    }

    public function revoke(UserInvitation $invitation): void
    {
        $invitation->delete();
        $this->log('Invitation révoquée', $invitation);
    }

    public function findValid(string $token): ?UserInvitation
    {
        return UserInvitation::validToken($token)->first();
    }

    /**
     * Create the account with the email and roles chosen by the admin, and use up the invitation.
     *
     * @return User|null Null when the link is no longer valid (used, revoked, replaced or expired)
     */
    public function accept(string $token, string $name, string $password): ?User
    {
        return DB::transaction(function () use ($token, $name, $password): ?User {
            // Row lock: the link works only once, even when submitted twice at the same time
            $invitation = UserInvitation::validToken($token)->lockForUpdate()->first();

            if ($invitation === null) {
                return null;
            }

            $user = new User(['name' => $name, 'email' => $invitation->email, 'password' => $password]);
            // The link was received at this address
            $user->email_verified_at = now();
            $user->save();
            $user->syncRoles($invitation->roles);

            $invitation->delete();
            $this->log('Invitation acceptée, compte créé', $invitation);

            return $user;
        });
    }

    private function log(string $event, UserInvitation $invitation): void
    {
        AdminActionLog::record(
            AdminActionLog::ACTION_USER_INVITATION,
            "{$event} : {$invitation->email} (".implode(', ', $invitation->roles).')'
        );
    }
}
