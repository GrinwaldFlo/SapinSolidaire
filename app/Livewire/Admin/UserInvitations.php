<?php

namespace App\Livewire\Admin;

use App\Models\User;
use App\Models\UserInvitation;
use App\Services\RoleAccessMap;
use App\Services\UserInvitationService;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Invitations section of the UserManagement page (admin only).
 */
class UserInvitations extends Component
{
    public string $email = '';

    /** @var array<int, string> */
    public array $selectedRoles = [];

    public function invite(UserInvitationService $invitations): void
    {
        $this->email = Str::lower(trim($this->email));

        $this->validate([
            'email' => [
                'required', 'string', 'email', 'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (User::whereRaw('LOWER(email) = ?', [$value])->exists()) {
                        $fail('Un compte existe déjà avec cette adresse : modifiez ses rôles dans la liste des utilisateurs.');
                    } elseif (UserInvitation::where('email', $value)->exists()) {
                        $fail('Cette adresse est déjà invitée : renvoyez ou révoquez son invitation.');
                    }
                },
            ],
            'selectedRoles' => ['required', 'array'],
            'selectedRoles.*' => ['string', Rule::in(RoleAccessMap::ROLES)],
        ], [
            'email.required' => "L'adresse e-mail est obligatoire.",
            'email.email' => "L'adresse e-mail n'est pas valide.",
            'selectedRoles.required' => 'Choisissez au moins un rôle.',
        ]);

        $invitations->invite($this->email, $this->selectedRoles, auth()->user());

        session()->flash('invitation-message', "Invitation envoyée à {$this->email}.");
        $this->reset('email', 'selectedRoles');
    }

    public function resend(string $invitationId, UserInvitationService $invitations): void
    {
        $invitation = UserInvitation::find($invitationId);

        if ($invitation) {
            $invitations->send($invitation, auth()->user());
            session()->flash('invitation-message', "Nouveau lien envoyé à {$invitation->email}, l'ancien ne fonctionne plus.");
        }
    }

    public function revoke(string $invitationId, UserInvitationService $invitations): void
    {
        $invitation = UserInvitation::find($invitationId);

        if ($invitation) {
            $invitations->revoke($invitation);
            session()->flash('invitation-message', "Invitation de {$invitation->email} révoquée.");
        }
    }

    public function render()
    {
        return view('livewire.admin.user-invitations', [
            'invitations' => UserInvitation::with('invitedBy')->orderBy('email')->get(),
            'roles' => RoleAccessMap::ROLES,
        ]);
    }
}
