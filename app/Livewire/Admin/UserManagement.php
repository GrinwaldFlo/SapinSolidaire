<?php

namespace App\Livewire\Admin;

use App\Models\AdminActionLog;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleAccessMap;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class UserManagement extends Component
{
    use WithPagination;

    public $roles;

    public ?string $editingUserId = null;

    public array $selectedRoles = [];

    public function mount(): void
    {
        $this->roles = Role::all();
    }

    public function editRoles(string $userId): void
    {
        $user = User::findOrFail($userId);
        $this->resetErrorBag();
        $this->editingUserId = $userId;
        $this->selectedRoles = $user->roles->pluck('name')->toArray();
    }

    public function saveRoles(): void
    {
        if (! $this->editingUserId) {
            return;
        }

        $user = User::findOrFail($this->editingUserId);
        $save = fn () => DB::transaction(fn () => $this->syncRolesAndLog($user));

        if (in_array(Role::ADMIN, $this->selectedRoles, true)) {
            $save();
        } elseif (! $user->withoutLosingLastAdmin($save)) {
            $this->addError('selectedRoles', "C'est le dernier administrateur : donnez d'abord ce rôle à quelqu'un d'autre.");

            return;
        }

        $this->editingUserId = null;
        $this->selectedRoles = [];

        session()->flash('message', 'Rôles mis à jour avec succès.');
    }

    private function syncRolesAndLog(User $user): void
    {
        $changes = array_filter($user->syncRoles($this->selectedRoles));

        if ($changes === []) {
            return;
        }

        $labels = ['added' => 'ajouté', 'removed' => 'retiré'];
        $summary = collect($changes)
            ->map(fn (array $roles, string $change): string => $labels[$change].' : '.implode(', ', $roles))
            ->implode(' ; ');

        AdminActionLog::record(
            AdminActionLog::ACTION_USER_ROLES_CHANGED,
            "Rôles de {$user->name} ({$user->email}) — {$summary}",
        );
    }

    public function cancelEdit(): void
    {
        $this->resetErrorBag();
        $this->editingUserId = null;
        $this->selectedRoles = [];
    }

    public function render(RoleAccessMap $roleAccessMap)
    {
        return view('livewire.admin.user-management', [
            'users' => User::with('roles')->paginate(200),
            'accessRoles' => RoleAccessMap::ROLES,
            'accessPages' => $roleAccessMap->pages(),
        ]);
    }
}
