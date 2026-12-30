<?php

use App\Models\Season;
use App\SystemTests\SystemTestEnvironment;
use App\SystemTests\SystemTestPaths;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/system-test-environment-'.uniqid();
    config(['system_tests.path' => $this->folder, 'mail.mailers.file.path' => $this->folder.'/mails']);
    File::ensureDirectoryExists($this->folder);
    $this->app['env'] = 'local';
});

afterEach(function () {
    $this->app['env'] = 'testing';
    File::deleteDirectory($this->folder);
});

it('moves every real season away during a run, ended ones included, then restores their dates', function () {
    $dates = [
        'ended' => [now()->subDays(60), now()->subDays(10)],
        'active' => [now()->subDays(5), now()->addDays(20)],
        'future' => [now()->addDays(100), now()->addDays(130)],
    ];
    foreach ($dates as $name => [$start, $end]) {
        Season::create(['name' => $name, 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString()]);
    }

    app(SystemTestEnvironment::class)->prepare();

    expect(Season::where('end_date', '>', now()->subYears(90)->toDateString())->count())->toBe(0)
        ->and(File::exists(SystemTestPaths::snapshot()))->toBeTrue();

    app(SystemTestEnvironment::class)->restore();

    foreach ($dates as $name => [$start, $end]) {
        $season = Season::where('name', $name)->sole();
        expect($season->start_date->toDateString())->toBe($start->toDateString())
            ->and($season->end_date->toDateString())->toBe($end->toDateString())
            ->and($season->modification_deadline)->toBeNull();
    }
    expect(File::exists(SystemTestPaths::snapshot()))->toBeFalse();
});
