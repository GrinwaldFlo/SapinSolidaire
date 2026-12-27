<?php

use App\Http\Controllers\AcceptInvitationController;
use App\Http\Controllers\EmailCodeLoginController;
use App\Http\Controllers\SecondFactorController;
use App\Livewire\Admin\AdminActionLogs;
use App\Livewire\Admin\ChildrenMonitoring;
use App\Livewire\Admin\CssShowcase;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\DevTools;
use App\Livewire\Admin\FamilyDuplicates;
use App\Livewire\Admin\FamilyManagement;
use App\Livewire\Admin\FamilySubmissionLogs;
use App\Livewire\Admin\FamilyValidation;
use App\Livewire\Admin\GiftDelivery;
use App\Livewire\Admin\GiftReception;
use App\Livewire\Admin\GiftsManagement;
use App\Livewire\Admin\LabelGeneration;
use App\Livewire\Admin\RegistrationFunnelStats;
use App\Livewire\Admin\Reminders;
use App\Livewire\Admin\SeasonManagement;
use App\Livewire\Admin\SendConfirmations;
use App\Livewire\Admin\SentMailsLog;
use App\Livewire\Admin\SettingsManagement;
use App\Livewire\Admin\Statistics;
use App\Livewire\Admin\TextsManagement;
use App\Livewire\Admin\UserManagement;
use App\Livewire\Admin\Validation;
use App\Livewire\Admin\ValidationMessageTemplates;
use App\Livewire\Family\GiftRequestForm;
use App\Livewire\Family\Home;
use App\Models\GeneratedPdf;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Family routes (public)
Route::get('/', Home::class)->name('home');
Route::get('/cadeau/{token}', GiftRequestForm::class)->name('gift.form');

// Staff invitation link (public registration does not exist)
Route::middleware(['guest', 'throttle:20,1'])->group(function () {
    Route::get('/invitation/{token}', [AcceptInvitationController::class, 'show'])->name('invitation.show');
    Route::post('/invitation/{token}', [AcceptInvitationController::class, 'store'])->name('invitation.store');
});

// 2FA code by email, once the password is accepted
Route::middleware(['guest', 'throttle:30,1'])->controller(EmailCodeLoginController::class)->group(function () {
    Route::get('/connexion/code-email', 'show')->name('email-code.show');
    Route::post('/connexion/code-email', 'store')->name('email-code.store');
    Route::post('/connexion/code-email/envoyer', 'send')->name('email-code.send');
});

// Passkey or 2FA required for some roles (RequireSecondFactor middleware)
Route::middleware('auth')->controller(SecondFactorController::class)->group(function () {
    Route::get('/double-authentification', 'setup')->name('second-factor.setup');
    Route::get('/double-authentification/confirmer', 'challenge')->name('second-factor.challenge');
    Route::post('/double-authentification/code', 'code')->name('second-factor.code');
});

// Admin routes
Route::prefix('admin')->middleware(['auth'])->group(function () {
    // Dashboard - accessible to all authenticated users with any role
    Route::get('/', Dashboard::class)
        ->middleware('any.role:'.Role::ADMIN.','.Role::VALIDATOR.','.Role::FAMILY_VALIDATOR.','.Role::ORGANIZER.','.Role::RECEPTION)
        ->name('admin.dashboard');

    // Family validation - FamilyValidator, Validator or Admin
    Route::get('/validation-familles', FamilyValidation::class)
        ->middleware('any.role:'.Role::FAMILY_VALIDATOR.','.Role::VALIDATOR.','.Role::ADMIN)
        ->name('admin.family-validation');

    // Validation - Validator or Admin
    Route::get('/validation', Validation::class)
        ->middleware('any.role:'.Role::VALIDATOR.','.Role::ADMIN)
        ->name('admin.validation');

    // Label generation - Organizer or Admin
    Route::get('/cartes', LabelGeneration::class)
        ->middleware('any.role:'.Role::ORGANIZER.','.Role::ADMIN)
        ->name('admin.labels');

    // Gift reception - Reception or Admin
    Route::get('/reception', GiftReception::class)
        ->middleware('any.role:'.Role::RECEPTION.','.Role::ADMIN)
        ->name('admin.reception');

    // Gift delivery - Reception or Admin
    Route::get('/remise', GiftDelivery::class)
        ->middleware('any.role:'.Role::RECEPTION.','.Role::ADMIN)
        ->name('admin.delivery');

    // Children monitoring - Organizer or Admin
    Route::get('/suivi', ChildrenMonitoring::class)
        ->middleware('any.role:'.Role::ORGANIZER.','.Role::ADMIN)
        ->name('admin.monitoring');

    // Send confirmations - Organizer or Admin
    Route::get('/convocations', SendConfirmations::class)
        ->middleware('any.role:'.Role::ORGANIZER.','.Role::ADMIN)
        ->name('admin.confirmations');

    // Family management - Organizer or Admin
    Route::get('/familles', FamilyManagement::class)
        ->middleware('any.role:'.Role::ORGANIZER.','.Role::ADMIN)
        ->name('admin.families');

    // Registration funnel statistics - Organizer or Admin
    Route::get('/suivi-inscriptions', RegistrationFunnelStats::class)
        ->middleware('any.role:'.Role::ORGANIZER.','.Role::ADMIN)
        ->name('admin.registration-funnel');

    // Proof of habitation image, active season only - Family validator, Validator or Admin
    Route::get('/justificatif/{giftRequest}', function (GiftRequest $giftRequest) {
        abort_unless($giftRequest->season_id === Season::getActive()?->id, 404);

        if (! $giftRequest->proof_of_habitation_path || ! Storage::disk('local')->exists($giftRequest->proof_of_habitation_path)) {
            abort(404);
        }

        return Storage::disk('local')->response($giftRequest->proof_of_habitation_path);
    })
        ->middleware('any.role:'.Role::FAMILY_VALIDATOR.','.Role::VALIDATOR.','.Role::ADMIN)
        ->name('admin.proof-of-habitation');

    // Download generated PDF - Organizer or Admin
    Route::get('/cartes/telecharger/{generatedPdf}', function (GeneratedPdf $generatedPdf) {
        if (! Storage::disk('local')->exists($generatedPdf->path)) {
            abort(404);
        }

        return Storage::disk('local')->download($generatedPdf->path, $generatedPdf->filename);
    })
        ->middleware('any.role:'.Role::ORGANIZER.','.Role::ADMIN)
        ->name('admin.labels.download');

    // Family duplicates - Admin only
    Route::get('/doublons', FamilyDuplicates::class)
        ->middleware('role:'.Role::ADMIN)
        ->name('admin.family-duplicates');

    // Admin only routes
    Route::middleware('role:'.Role::ADMIN)->group(function () {
        Route::get('/statistiques', Statistics::class)->name('admin.statistics');
        Route::get('/saisons', SeasonManagement::class)->name('admin.seasons');
        Route::get('/relances', Reminders::class)->name('admin.reminders');
        Route::get('/utilisateurs', UserManagement::class)->name('admin.users');
        Route::get('/parametres', SettingsManagement::class)->name('admin.settings');
        Route::get('/parametres-cadeaux', GiftsManagement::class)->name('admin.gifts-management');
        Route::get('/parametres-textes', TextsManagement::class)->name('admin.texts-management');
        Route::get('/messages-validation', ValidationMessageTemplates::class)->name('admin.validation-messages');
        Route::get('/journal-mails', SentMailsLog::class)->name('admin.mail-logs');
        Route::get('/journal-actions-admin', AdminActionLogs::class)->name('admin.admin-action-logs');
        Route::get('/journal-demandes-familles', FamilySubmissionLogs::class)->name('admin.family-submission-logs');

        Route::middleware('not.production')->group(function () {
            Route::get('/dev-tools', DevTools::class)->name('admin.dev-tools');
            Route::get('/css-showcase', CssShowcase::class)->name('admin.css-showcase');
        });
    });
});

// Redirect old dashboard route
Route::view('dashboard', 'dashboard')
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

require __DIR__.'/settings.php';
