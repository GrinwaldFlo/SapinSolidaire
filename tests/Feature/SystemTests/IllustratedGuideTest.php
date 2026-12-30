<?php

use App\SystemTests\Report\IllustratedGuide;
use App\SystemTests\SystemTestJournal;
use App\SystemTests\SystemTestPaths;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/illustrated-guide-'.uniqid();
    config([
        'system_tests.path' => $this->folder.'/run',
        'system_tests.run_folder' => 'guide',
        'system_tests.guide_public_path' => $this->folder.'/public',
    ]);

    File::ensureDirectoryExists(SystemTestPaths::screenshots());
    File::put(SystemTestPaths::screenshots('001.png'), 'image');

    SystemTestJournal::record(SystemTestJournal::GUIDE_CHAPTER, [
        'number' => 1, 'title' => 'Créer la saison', 'actor' => 'admin', 'text' => 'Introduction',
    ]);
    SystemTestJournal::record(SystemTestJournal::GUIDE_STEP, [
        'chapter' => 1, 'number' => 1, 'title' => 'Remplir la saison', 'text' => 'Texte **important** <script>alert(1)</script>',
        'marks' => ['Date de début'], 'kind' => 'desktop', 'image' => 'screenshots/001.png', 'subject' => null,
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->folder);
});

it('writes the chapters and their steps with the screenshots next to the page', function () {
    $html = File::get(app(IllustratedGuide::class)->write());

    expect($html)->toContain('1. Créer la saison')
        ->and($html)->toContain('Remplir la saison')
        ->and($html)->toContain('<strong>important</strong>')
        ->and($html)->toContain('<li>Date de début</li>')
        ->and($html)->toContain('src="screenshots/001.png"')
        ->and($html)->not->toContain('<script>alert(1)</script>')
        ->and(File::exists($this->folder.'/public/screenshots/001.png'))->toBeTrue();
});

it('lists the pages per role without the development pages', function () {
    $html = File::get(app(IllustratedGuide::class)->write());

    expect($html)->toContain('Validation familles')
        ->and($html)->not->toContain('Dev Tools')
        ->and($html)->not->toContain('CSS Showcase');
});

it('keeps the files of the guide apart from those of the test report, with one shared snapshot', function () {
    expect(SystemTestPaths::journal())->toBe($this->folder.'/run/guide/resultats/journal.jsonl')
        ->and(SystemTestPaths::snapshot())->toBe($this->folder.'/run/snapshot.json');

    config(['system_tests.run_folder' => '']);

    expect(SystemTestPaths::journal())->toBe($this->folder.'/run/resultats/journal.jsonl');
});
