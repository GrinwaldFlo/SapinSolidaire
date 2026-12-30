<?php

use App\Livewire\Admin\Reminders;
use App\Livewire\Family\GiftRequestForm;
use App\Mail\NewSeasonInvitationMail;
use App\Models\Child;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\RegistrationFunnelCounter;
use App\Models\Role;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\CustomText;
use App\Services\NewSeasonInvitation;
use App\Services\NewSeasonInvitationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    // Fixed date: seasons around it never cross a year end
    $this->travelTo('2026-11-10 10:00:00');
    Mail::fake();
    Setting::clearCache();

    Role::firstOrCreate(['name' => Role::ADMIN]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);

    $this->createSeason = fn (int $year): Season => Season::create([
        'name' => "Noël {$year}",
        'start_date' => "{$year}-11-01",
        'end_date' => "{$year}-12-20",
    ]);
    $this->season = ($this->createSeason)(2026);
    $this->previous = ($this->createSeason)(2025);

    $this->createRequest = function (Family $family, Season $season, array $birthYears = [2018], string $status = GiftRequest::STATUS_VALIDATED): GiftRequest {
        $request = GiftRequest::create(['family_id' => $family->id, 'season_id' => $season->id, 'status' => $status]);

        foreach ($birthYears as $birthYear) {
            Child::create([
                'gift_request_id' => $request->id,
                'first_name' => "Enfant{$birthYear}",
                'gender' => Child::GENDER_GIRL,
                'anonymous' => false,
                'birth_year' => $birthYear,
                'gift' => 'Puzzle',
                'status' => Child::STATUS_GIVEN,
            ]);
        }

        return $request;
    };

    // Family with a request in the previous season
    $this->createFamily = function (string $name, array $birthYears = [2018], array $attributes = []): Family {
        $family = Family::create([
            'email' => strtolower($name).'@example.com',
            'first_name' => 'Jean',
            'last_name' => $name,
            'street_name' => 'Rue de la Gare',
            'house_no' => '1',
            'postal_code' => '1000',
            'city' => 'Lausanne',
            'phone' => '0791234567',
            ...$attributes,
        ]);
        ($this->createRequest)($family, $this->previous, $birthYears);

        return $family;
    };

    $this->invitations = fn () => app(NewSeasonInvitationService::class)->invitations($this->season);
    $this->reasonOf = fn (Family $family): ?string => ($this->invitations)()
        ->first(fn (NewSeasonInvitation $invitation) => $invitation->family->is($family))->blockedReason();
    $this->page = fn () => Livewire::actingAs($this->admin)->test(Reminders::class)->set('tab', Reminders::LIST_NEW_SEASON);
});

test('lists only the families of the last season having requests', function () {
    $family = ($this->createFamily)('Dupont');
    ($this->createRequest)(($this->createFamily)('Refusee'), ($this->createSeason)(2023));

    $older = Family::create([...$family->only(['first_name', 'street_name', 'house_no', 'postal_code', 'city', 'phone']), 'email' => 'ancienne@example.com', 'last_name' => 'Ancienne']);
    ($this->createRequest)($older, Season::where('name', 'Noël 2023')->first());

    // A season without any request is not the last season of the families
    Season::create(['name' => 'Vide', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31']);

    expect(($this->invitations)()->map(fn ($invitation) => $invitation->family->last_name)->all())->toBe(['Dupont', 'Refusee']);
});

test('a family needs a child still of the right age this year', function () {
    Setting::setValue(Setting::MAX_CHILD_AGE, 12);

    // 12 years old on 31.12.2026: accepted, 13: too old
    expect(($this->reasonOf)(($this->createFamily)('Douze', [2014])))->toBeNull()
        ->and(($this->reasonOf)(($this->createFamily)('Treize', [2013])))->toBe('Aucun enfant de 12 ans ou moins')
        ->and(($this->reasonOf)(($this->createFamily)('Mixte', [2010, 2019])))->toBeNull()
        ->and(($this->reasonOf)(($this->createFamily)('Sans', [])))->toBe('Aucun enfant de 12 ans ou moins');
});

test('a family at the consecutive years limit cannot be invited', function () {
    $family = ($this->createFamily)('Habituee');
    expect(($this->reasonOf)($family))->toBeNull();

    // Limit of 3 by default: requests in the two previous years
    $request = ($this->createRequest)($family, ($this->createSeason)(2024));
    expect(($this->reasonOf)($family))->toBe("Limite d'années consécutives atteinte");

    // A refused year is not counted
    $request->update(['status' => GiftRequest::STATUS_REJECTED]);
    expect(($this->reasonOf)($family))->toBeNull();

    $request->update(['status' => GiftRequest::STATUS_VALIDATED]);
    Setting::setValue(Setting::MAX_CONSECUTIVE_YEARS, 0);
    expect(($this->reasonOf)($family))->toBeNull();
});

test('excluded and already registered families cannot be invited', function () {
    $excluded = ($this->createFamily)('Exclue', [2018], ['excluded_at' => now()]);
    $registered = ($this->createFamily)('Inscrite');
    ($this->createRequest)($registered, $this->season, [2018], GiftRequest::STATUS_PENDING);

    expect(($this->reasonOf)($excluded))->toBe('Famille exclue')
        ->and(($this->reasonOf)($registered))->toBe('Déjà inscrite cette saison');
});

test('the invitation is sent with an access link to the selected families only', function () {
    $selected = ($this->createFamily)('Choisie');
    $other = ($this->createFamily)('Autre');
    $tooOld = ($this->createFamily)('Grands', [2005]);

    ($this->page)()
        ->assertSee('Nouvelle saison (2)')
        ->assertSee('Noël 2025')
        ->assertSee('Aucun enfant de 12 ans ou moins')
        // The browser may send any id: a family that cannot be invited is skipped
        ->set('selectedFamilyIds', [$selected->id, $tooOld->id])
        ->call('sendNewSeasonInvitations')
        ->assertSee('Invitation envoyée à 1 famille(s)')
        ->assertSet('selectedFamilyIds', []);

    $token = EmailToken::where('email', $selected->email)->sole();
    Mail::assertQueuedCount(1);
    Mail::assertQueued(NewSeasonInvitationMail::class, fn (NewSeasonInvitationMail $mail) => $mail->hasTo($selected->email) && $mail->token === $token->token);
    expect(SentMailLog::where('purpose', SentMailLog::PURPOSE_NEW_SEASON_INVITATION)->pluck('recipient_email')->all())->toBe([$selected->email])
        ->and(EmailToken::where('email', $other->email)->exists())->toBeFalse();
});

test('an invited family is counted in the registration statistics only once it opens its link', function () {
    $family = ($this->createFamily)('Dupont');
    ($this->createFamily)('Martin');
    app(NewSeasonInvitationService::class)->send($this->season, Family::pluck('id')->all());

    expect(RegistrationFunnelCounter::count())->toBe(0);

    $token = EmailToken::where('email', $family->email)->sole()->token;
    Livewire::test(GiftRequestForm::class, ['token' => $token]);
    Livewire::test(GiftRequestForm::class, ['token' => $token]);

    expect(RegistrationFunnelCounter::where('season_id', $this->season->id)->pluck('count', 'step')->all())->toEqual([
        RegistrationFunnelCounter::STEP_LINK_REQUESTED => 1,
        RegistrationFunnelCounter::STEP_LINK_OPENED => 1,
    ]);
});

test('a family just invited cannot be invited again, later only by checking it', function () {
    $invited = ($this->createFamily)('Invitee');
    $waiting = ($this->createFamily)('Attente');
    $service = app(NewSeasonInvitationService::class);

    expect($service->send($this->season, [$invited->id]))->toBe(1)
        ->and($service->send($this->season, [$invited->id]))->toBe(0)
        ->and(($this->reasonOf)($invited))->toContain('moins de 10 minutes');

    $this->travel(1)->days();

    ($this->page)()
        ->call('toggleAll', Reminders::LIST_NEW_SEASON)
        ->assertSet('selectedFamilyIds', [$waiting->id])
        ->call('toggleAll', Reminders::LIST_NEW_SEASON)
        ->assertSet('selectedFamilyIds', []);

    expect($service->send($this->season, [$invited->id]))->toBe(1);
});

test('a family that registered after the page was opened is not invited', function () {
    $family = ($this->createFamily)('Rapide');
    $page = ($this->page)()->set('selectedFamilyIds', [$family->id]);
    ($this->createRequest)($family, $this->season);

    $page->call('sendNewSeasonInvitations')->assertSee('Aucune invitation envoyée');
    Mail::assertNothingQueued();
});

test('no invitation is sent when registrations are blocked', function () {
    $family = ($this->createFamily)('Bloquee');
    Setting::setValue(Setting::REGISTRATION_BLOCKED, '1');

    ($this->page)()
        ->assertSee('aucune invitation ne peut être envoyée')
        ->set('selectedFamilyIds', [$family->id])
        ->call('sendNewSeasonInvitations');

    Mail::assertNothingQueued();
});

test('no invitation is possible without active season', function () {
    $family = ($this->createFamily)('Fermee');
    $this->season->update(['start_date' => '2026-11-20']);

    ($this->page)()
        ->assertSee("Aucune saison n'est actuellement active", false)
        ->set('selectedFamilyIds', [$family->id])
        ->call('sendNewSeasonInvitations');

    Mail::assertNothingQueued();
});

test('the list does not run one query per family', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->invitations)();

        return count(DB::getQueryLog());
    };

    ($this->createFamily)('Une');
    $count();
    $queries = $count();
    foreach (['Deux', 'Trois', 'Quatre'] as $name) {
        ($this->createFamily)($name);
    }

    expect($count())->toBe($queries);
});

test('the invitation texts are customizable', function () {
    $mail = new NewSeasonInvitationMail('famille@example.com', 'jeton', 'Dupont', 'Noël 2026');
    $mail->assertSeeInHtml('Les inscriptions pour la nouvelle saison sont ouvertes');
    $mail->assertSeeInHtml('pour faire votre demande');
    $mail->assertSeeInHtml('/cadeau/jeton');
    $mail->assertSeeInText('pour faire votre demande');

    Setting::setValue(CustomText::MAIL_NEW_SEASON_SUBJECT, 'Bienvenue à {saison}');
    Setting::setValue(CustomText::MAIL_NEW_SEASON_INTRO, 'Chère famille {famille}');
    Setting::setValue(CustomText::MAIL_NEW_SEASON_CLOSING, 'À bientôt pour {saison}');

    $mail = new NewSeasonInvitationMail('famille@example.com', 'jeton', 'Dupont', 'Noël 2026');
    $mail->assertHasSubject('Bienvenue à Noël 2026');
    $mail->assertSeeInHtml('Chère famille Dupont');
    $mail->assertSeeInHtml('À bientôt pour Noël 2026');
});
