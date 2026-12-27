<?php

namespace Tests;

use App\Models\User;
use App\Services\SecondFactor;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Log in with a 2FA code already given, as required to open pages with the admin and organizer roles
     * (Livewire::test() does not need it).
     */
    public function actingAsVerified(User $user): static
    {
        $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user);
        app(SecondFactor::class)->markVerified($user);

        return $this;
    }
}
