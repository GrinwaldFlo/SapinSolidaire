<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\UserLoginLog;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;

class RecordUserLogin
{
    public function __construct(private UserLoginLog $log) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->log->recordLogin($event->user, Auth::guard($event->guard)->viaRemember());
        }
    }
}
