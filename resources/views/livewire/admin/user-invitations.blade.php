<div class="page-stack">
    <h2 class="section-title">Inviter un utilisateur</h2>

    @if(session()->has('invitation-message'))
        <div class="notice-success">{{ session('invitation-message') }}</div>
    @endif

    <form wire:submit="invite" class="card page-stack">
        <div>
            <label for="invitation-email" class="field-label">Adresse e-mail</label>
            <input type="email" id="invitation-email" wire:model="email" required autocomplete="off"
                class="{{ $errors->has('email') ? 'field-input-error' : 'field-input' }}">
            @error('email') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <span class="field-label">Rôles</span>
            <div class="checkbox-group">
                @foreach($roles as $role)
                    <label class="checkbox-option">
                        <input type="checkbox" wire:model="selectedRoles" value="{{ $role }}" class="checkbox-input">
                        {{ ucfirst($role) }}
                    </label>
                @endforeach
            </div>
            @error('selectedRoles') <p class="field-error">{{ $message }}</p> @enderror
            @error('selectedRoles.*') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div class="action-bar">
            <button type="submit" class="btn-confirm" wire:loading.attr="disabled" wire:target="invite">Envoyer l'invitation</button>
        </div>
    </form>

    @if($invitations->isNotEmpty())
        <div class="table-container">
            <table class="table-full">
                <thead class="table-head">
                    <tr>
                        <th class="table-header">Invitation en attente</th>
                        <th class="table-header">Rôles</th>
                        <th class="table-header">Validité</th>
                        <th class="table-header">Actions</th>
                    </tr>
                </thead>
                <tbody class="table-divider">
                    @foreach($invitations as $invitation)
                        <tr wire:key="invitation-{{ $invitation->id }}">
                            <td class="table-cell">
                                {{ $invitation->email }}
                                <span class="cell-subtext">Invité par {{ $invitation->invitedBy?->name ?? '—' }}</span>
                            </td>
                            <td class="table-cell">
                                <div class="badge-row">
                                    @foreach($invitation->roles as $role)
                                        <span class="badge--info">{{ ucfirst($role) }}</span>
                                    @endforeach
                                </div>
                            </td>
                            <td class="table-cell">
                                @if($invitation->isExpired())
                                    <span class="badge--warning">Expirée</span>
                                @else
                                    Jusqu'au {{ $invitation->expires_at->format('d.m.Y') }}
                                @endif
                            </td>
                            <td class="table-cell">
                                <div class="action-bar">
                                    <button type="button" wire:click="resend('{{ $invitation->id }}')" wire:loading.attr="disabled" class="btn-secondary btn-sm">Renvoyer</button>
                                    <button type="button" wire:click="revoke('{{ $invitation->id }}')" wire:confirm="Révoquer l'invitation de {{ $invitation->email }} ?" class="btn-danger btn-sm">Révoquer</button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
