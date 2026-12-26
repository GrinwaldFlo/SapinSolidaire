<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\UserSessions;
use Illuminate\Auth\Events\Login;

class StartUserSession
{
    public function __construct(private UserSessions $sessions) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->sessions->start($event->user);
        }
    }
}
