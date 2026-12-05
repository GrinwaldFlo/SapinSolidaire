<?php

use App\SystemTests\Report\SystemTestReport;
use App\SystemTests\SystemTestJournal;
use App\SystemTests\SystemTestPaths;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/system-test-report-'.uniqid();
    config([
        'system_tests.path' => $this->folder.'/run',
        'system_tests.public_path' => $this->folder.'/public',
        'mail.mailers.file.path' => $this->folder.'/mails',
    ]);
    File::ensureDirectoryExists(dirname(SystemTestPaths::junit()));

    File::put(SystemTestPaths::junit(), <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="System">
            <testcase name="it LIM-01 : correction demandée" file="tests/Browser/System/CasLimitesTest.php::it LIM-01 : correction demandée" time="1.5"/>
            <testcase name="test without scenario" file="tests/Browser/System/OtherTest.php::test without scenario" time="0.5"/>
          </testsuite>
        </testsuites>
        XML);

    SystemTestJournal::record(SystemTestJournal::SCENARIO_STARTED, [
        'scenario' => 'LIM-01',
        'title' => 'Correction demandée',
        'description' => 'Description',
        'group' => 'Cas particuliers et limites',
        'test' => 'it LIM-01 : correction demandée',
    ]);
    SystemTestJournal::record(SystemTestJournal::SCENARIO_FINISHED, ['scenario' => 'LIM-01', 'status' => SystemTestJournal::STATUS_PASSED]);
});

afterEach(function () {
    File::deleteDirectory($this->folder);
});

it('shows the test names without the "it" prefix of Pest', function () {
    $html = File::get(app(SystemTestReport::class)->write());

    expect($html)->toContain('>LIM-01 : correction demandée</a>')
        ->and($html)->not->toContain('it LIM-01')
        ->and($html)->toContain('test without scenario');
});

it('links each test to the details of its scenario', function () {
    $html = File::get(app(SystemTestReport::class)->write());

    expect($html)->toContain('<a href="#LIM-01">LIM-01 : correction demandée</a>')
        ->and($html)->toContain('id="LIM-01"')
        ->and($html)->not->toContain('href="#">');
});

it('shows the test file without the test name', function () {
    $html = File::get(app(SystemTestReport::class)->write());

    expect($html)->toContain('tests/Browser/System/CasLimitesTest.php</td>')
        ->and($html)->not->toContain('CasLimitesTest.php::');
});
