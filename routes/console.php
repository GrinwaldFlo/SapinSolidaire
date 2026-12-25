<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule token cleanup daily
Schedule::command('tokens:clean')->daily();

// Delete the proofs of habitation one week after the end of their season (also while the site is locked)
Schedule::command('proofs:purge')->dailyAt('03:30');
