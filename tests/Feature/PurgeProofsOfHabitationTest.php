<?php

use App\Models\AdminActionLog;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Services\ProofOfHabitationPurger;
use App\SystemTests\SystemTestPaths;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

beforeEach(function () {
    $this->travelTo('2027-01-07 03:30:00');
    Storage::fake('local');

    // Never look at the snapshot of a real browser test run
    $this->testRunPath = storage_path('framework/testing/system-tests-'.uniqid());
    config(['system_tests.path' => $this->testRunPath]);
});

afterEach(fn () => File::deleteDirectory($this->testRunPath));

function storeProofFile(string $name, int $ageInHours = 48): string
{
    $path = ProofOfHabitationPurger::DIRECTORY.'/'.$name;
    Storage::disk('local')->put($path, 'content');
    touch(Storage::disk('local')->path($path), now()->subHours($ageInHours)->timestamp);

    return $path;
}

function requestWithProof(string $seasonEnd, string $file): GiftRequest
{
    $season = Season::create([
        'name' => 'Saison '.$seasonEnd,
        'start_date' => now()->parse($seasonEnd)->subDays(60),
        'end_date' => $seasonEnd,
    ]);
    $family = Family::create([
        'email' => $file.'@example.com',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'street_name' => 'Rue de la Gare',
        'house_no' => '1',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '0791234567',
    ]);

    return GiftRequest::create([
        'family_id' => $family->id,
        'season_id' => $season->id,
        'status' => GiftRequest::STATUS_VALIDATED,
        'proof_of_habitation_path' => storeProofFile($file),
    ]);
}

test('a proof is deleted from the seventh day after the end of the season', function () {
    $request = requestWithProof('2026-12-31', 'proof.jpg');
    $path = $request->proof_of_habitation_path;
    $updatedAt = $request->fresh()->updated_at;

    $this->artisan('proofs:purge')->assertSuccessful();

    Storage::disk('local')->assertMissing($path);
    expect($request->fresh()->proof_of_habitation_path)->toBeNull()
        ->and($request->fresh()->status)->toBe(GiftRequest::STATUS_VALIDATED)
        ->and($request->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and(AdminActionLog::where('action_type', AdminActionLog::ACTION_PROOFS_PURGED)->count())->toBe(1);
});

test('a proof is kept until then', function (string $seasonEnd) {
    $request = requestWithProof($seasonEnd, 'proof.jpg');

    $this->artisan('proofs:purge')->assertSuccessful();

    Storage::disk('local')->assertExists($request->proof_of_habitation_path);
    expect($request->fresh()->proof_of_habitation_path)->not->toBeNull()
        ->and(AdminActionLog::count())->toBe(0);
})->with(['ended six days ago' => '2027-01-01', 'active season' => '2027-01-20', 'future season' => '2027-12-31']);

test('dry run deletes nothing', function () {
    $request = requestWithProof('2025-12-31', 'proof.jpg');
    $unlinked = storeProofFile('unlinked.jpg');

    $this->artisan('proofs:purge --dry-run')
        ->expectsOutputToContain('Justificatifs de saisons terminées : 1')
        ->expectsOutputToContain('Fichiers sans demande : 1')
        ->assertSuccessful();

    Storage::disk('local')->assertExists([$request->proof_of_habitation_path, $unlinked]);
    expect($request->fresh()->proof_of_habitation_path)->not->toBeNull();
});

test('files without request are deleted, except recent ones', function () {
    $old = storeProofFile('old.jpg');
    $recent = storeProofFile('recent.jpg', 1);
    Storage::disk('local')->put('generated-pdfs/labels.pdf', 'content');
    touch(Storage::disk('local')->path('generated-pdfs/labels.pdf'), now()->subYear()->timestamp);

    $this->artisan('proofs:purge')->assertSuccessful();

    Storage::disk('local')->assertMissing($old);
    Storage::disk('local')->assertExists([$recent, 'generated-pdfs/labels.pdf']);
});

test('abandoned temporary uploads are deleted, except recent ones', function () {
    $disk = FileUploadConfiguration::storage();

    foreach (['old.jpg' => 48, 'recent.jpg' => 1] as $name => $hours) {
        $disk->put(FileUploadConfiguration::path($name), 'content');
        touch($disk->path(FileUploadConfiguration::path($name)), now()->subHours($hours)->timestamp);
    }

    $this->artisan('proofs:purge')->assertSuccessful();

    expect($disk->exists(FileUploadConfiguration::path('old.jpg')))->toBeFalse()
        ->and($disk->exists(FileUploadConfiguration::path('recent.jpg')))->toBeTrue();
});

test('a request whose file is already missing is cleared', function () {
    $request = requestWithProof('2025-12-31', 'proof.jpg');
    Storage::disk('local')->delete($request->proof_of_habitation_path);

    $this->artisan('proofs:purge')->assertSuccessful();

    expect($request->fresh()->proof_of_habitation_path)->toBeNull();
});

test('a file that cannot be deleted stays linked for the next run and is reported', function () {
    $request = requestWithProof('2025-12-31', 'proof.jpg');

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->andReturnFalse();
    $disk->shouldReceive('allFiles')->andReturn([]);
    Storage::set('local', $disk);

    $this->artisan('proofs:purge')->assertFailed();

    expect($request->fresh()->proof_of_habitation_path)->not->toBeNull();
});

test('nothing is deleted during a browser test run', function () {
    $request = requestWithProof('2025-12-31', 'proof.jpg');
    File::ensureDirectoryExists(dirname(SystemTestPaths::snapshot()));
    File::put(SystemTestPaths::snapshot(), '{}');

    $this->artisan('proofs:purge')->assertFailed();

    Storage::disk('local')->assertExists($request->proof_of_habitation_path);
});

test('the purge is scheduled every day and runs while the site is locked', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'proofs:purge'));

    expect($event?->expression)->toBe('30 3 * * *');

    config(['app.site_locked' => true]);
    $request = requestWithProof('2025-12-31', 'proof.jpg');

    $this->artisan('proofs:purge')->assertSuccessful();

    expect($request->fresh()->proof_of_habitation_path)->toBeNull();
});
