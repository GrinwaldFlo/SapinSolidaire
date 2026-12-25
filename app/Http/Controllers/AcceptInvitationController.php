<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Services\UserInvitationService;
use App\Services\UserLoginLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Public page of an invitation link: the invited person chooses a name and a password.
 */
class AcceptInvitationController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private UserInvitationService $invitations) {}

    public function show(string $token): Response
    {
        $invitation = $this->invitations->findValid($token);

        // The address holds the token: neither cached nor sent to another site
        return response()
            ->view('pages::auth.accept-invitation', ['invitation' => $invitation, 'token' => $token], $invitation ? 200 : 404)
            ->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store, private']);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->invitations->findValid($token);

        if ($invitation === null) {
            return redirect()->route('invitation.show', $token);
        }

        // Email and roles come from the invitation, never from the form
        $validated = Validator::make([
            ...$request->only(['name', 'password', 'password_confirmation']),
            'email' => $invitation->email,
        ], [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = $this->invitations->accept($token, $validated['name'], $validated['password']);

        if (! $user instanceof User) {
            return redirect()->route('invitation.show', $token);
        }

        app(UserLoginLog::class)->useMethod(UserLoginLog::METHOD_INVITATION);
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
