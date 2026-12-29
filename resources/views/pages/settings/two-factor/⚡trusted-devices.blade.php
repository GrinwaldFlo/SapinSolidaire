<?php

use App\Models\TrustedDevice;
use App\Services\TrustedDevices;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Devices where no second factor is asked.
 */
new class extends Component {
    #[Computed]
    public function devices(): Collection
    {
        return Auth::user()->trustedDevices()->valid()->latest('last_used_at')->get();
    }

    #[Computed]
    public function currentDeviceId(): ?string
    {
        return app(TrustedDevices::class)->current(Auth::user())?->id;
    }

    #[On('trusted-devices-changed')]
    public function refreshDevices(): void
    {
        unset($this->devices, $this->currentDeviceId);
    }

    public function forget(string $deviceId): void
    {
        Auth::user()->trustedDevices()->whereKey($deviceId)->delete();
        $this->refreshDevices();
    }
}; ?>

<div class="page-stack">
    @if($this->devices->isNotEmpty())
        <flux:heading size="lg" level="3">{{ __('Trusted devices') }}</flux:heading>
        <flux:text>{{ __('Neither code nor passkey is asked on these devices for :days days after each login.', ['days' => TrustedDevice::VALIDITY_DAYS]) }}</flux:text>

        <ul class="passkey-list">
            @foreach($this->devices as $device)
                <li class="passkey-item" wire:key="device-{{ $device->id }}">
                    <div>
                        <flux:heading>
                            {{ $device->name }}
                            @if($device->id === $this->currentDeviceId)
                                <flux:badge size="sm" color="green">{{ __('This device') }}</flux:badge>
                            @endif
                        </flux:heading>
                        <flux:text>{{ __('Last login on :date', ['date' => App\Support\LocalTime::format($device->last_used_at, 'd.m.Y')]) }}</flux:text>
                    </div>

                    <flux:button variant="danger" size="sm" wire:click="forget('{{ $device->id }}')">{{ __('Forget') }}</flux:button>
                </li>
            @endforeach
        </ul>
    @endif
</div>
