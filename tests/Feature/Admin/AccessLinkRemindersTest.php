<?php

use App\Livewire\Admin\Reminders;
use App\Mail\AccessLinkMail;
use App\Mail\AccessLinkReminderMail;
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
use App\Services\AccessLinkReminderService;
use App\Services\CustomText;
use App\Services\UnusedAccessLink;
use App\Support\LocalTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();

    Role::firstOrCreate(['name' => Role::ADMIN]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);

    $this->season = Season::create([
        'name' => 'Noël 2026',
        'start_date' => now()->subDays(10),
        'end_date' => now()->addDays(30),
    ]);

    $this->linkRequested = function (string $email, $at = null): SentMailLog {
        $log = SentMailLog::create([
            'recipient_email' => $email,
            'purpose' => SentMailLog::PURPOSE_ACCESS_LINK,
            'mailable_class' => AccessLinkMail::class,
            'sent_by_label' => 'Famille',
        ]);
        $log->forceFill(['created_at' => $at ?? now()->subDays(3)])->save();

        return $log;
    };

    $this->createFamily = fn (string $email, array $attributes = []): Family => Family::create([
        'email' => $email,
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'street_name' => 'Rue de la Gare',
        'house_no' => '1',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '0791234567',
        ...$attributes,
    ]);

    $this->createRequest = fn (Family $family, Season $season): GiftRequest => GiftRequest::create([
        'family_id' => $family->id,
        'season_id' => $season->id,
        'status' => GiftRequest::STATUS_PENDING,
    ]);

    $this->listedEmails = fn (): array => app(AccessLinkReminderService::class)
        ->unusedLinks($this->season)->pluck('email')->all();
});

test('lists the emails that requested a link this season without registering a request', function () {
    ($this->linkRequested)('nouvelle@example.com');
    ($this->linkRequested)('ancienne@example.com');
    ($this->createFamily)('ancienne@example.com');

    ($this->linkRequested)('inscrite@example.com');
    ($this->createRequest)(($this->createFamily)('inscrite@example.com'), $this->season);

    ($this->linkRequested)('avant-saison@example.com', now()->subDays(20));

    expect(($this->listedEmails)())->toEqualCanonicalizing(['nouvelle@example.com', 'ancienne@example.com']);
});

test('emails are compared without case', function () {
    ($this->linkRequested)('Inscrite@Example.com');
    ($this->createRequest)(($this->createFamily)('inscrite@example.com'), $this->season);

    ($this->linkRequested)('Double@example.com', now()->subDays(5));
    ($this->linkRequested)('double@example.com', now()->subDays(2));

    $links = app(AccessLinkReminderService::class)->unusedLinks($this->season);

    expect($links)->toHaveCount(1)
        ->and($links->first()->requestCount)->toBe(2)
        ->and($links->first()->lastRequestedAt->isSameDay(now()->subDays(2)))->toBeTrue();
});

test('blocked families are not listed', function () {
    ($this->linkRequested)('exclue@example.com');
    ($this->createFamily)('exclue@example.com', ['excluded_at' => now()]);

    // Consecutive years limit (3 by default): requests in the two previous years
    ($this->linkRequested)('limite@example.com');
    $limited = ($this->createFamily)('limite@example.com');
    foreach ([1, 2] as $yearsAgo) {
        $season = Season::create([
            'name' => "Noël -{$yearsAgo}",
            'start_date' => now()->subYears($yearsAgo)->subDays(10),
            'end_date' => now()->subYears($yearsAgo)->addDays(30),
        ]);
        ($this->createRequest)($limited, $season)->update(['status' => GiftRequest::STATUS_VALIDATED]);
    }

    ($this->linkRequested)('libre@example.com');

    expect(($this->listedEmails)())->toBe(['libre@example.com']);
});

test('families over the consecutive years limit are listed when the limit is disabled', function () {
    Setting::setValue(Setting::MAX_CONSECUTIVE_YEARS, 0);

    ($this->linkRequested)('limite@example.com');
    $family = ($this->createFamily)('limite@example.com');
    foreach ([1, 2, 3] as $yearsAgo) {
        $season = Season::create([
            'name' => "Noël -{$yearsAgo}",
            'start_date' => now()->subYears($yearsAgo)->subDays(10),
            'end_date' => now()->subYears($yearsAgo)->addDays(30),
        ]);
        ($this->createRequest)($family, $season)->update(['status' => GiftRequest::STATUS_VALIDATED]);
    }

    expect(($this->listedEmails)())->toBe(['limite@example.com']);
});

test('the link status is known only while the token exists', function () {
    ($this->linkRequested)('ouvert@example.com');
    EmailToken::createForEmail('ouvert@example.com')->update(['funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_REQUESTED, RegistrationFunnelCounter::STEP_LINK_OPENED]]);

    ($this->linkRequested)('non-ouvert@example.com');
    EmailToken::createForEmail('non-ouvert@example.com')->update(['funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_REQUESTED]]);

    ($this->linkRequested)('inconnu@example.com');

    $statuses = app(AccessLinkReminderService::class)->unusedLinks($this->season)
        ->mapWithKeys(fn (UnusedAccessLink $link) => [$link->email => $link->linkStatus])->all();

    expect($statuses)->toEqual([
        'ouvert@example.com' => UnusedAccessLink::LINK_OPENED,
        'non-ouvert@example.com' => UnusedAccessLink::LINK_NOT_OPENED,
        'inconnu@example.com' => UnusedAccessLink::LINK_UNKNOWN,
    ]);
});

test('an expired token is ignored, even when it was opened', function () {
    ($this->linkRequested)('expire@example.com');
    EmailToken::createForEmail('expire@example.com')->update([
        'funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_OPENED],
        'expires_at' => now()->subHour(),
    ]);

    $link = app(AccessLinkReminderService::class)->unusedLinks($this->season)->first();

    expect($link->linkStatus)->toBe(UnusedAccessLink::LINK_UNKNOWN)
        ->and($link->canBeReminded())->toBeTrue();
});

test('the link status is read from the valid token when an expired one remains with another case', function () {
    ($this->linkRequested)('famille@example.com');
    EmailToken::create([
        'email' => 'Famille@example.com',
        'token' => 'ancien',
        'expires_at' => now()->subHour(),
        'funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_OPENED],
    ]);
    EmailToken::create([
        'email' => 'famille@example.com',
        'token' => 'nouveau',
        'expires_at' => now()->addDay(),
        'funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_REQUESTED],
    ]);

    expect(app(AccessLinkReminderService::class)->unusedLinks($this->season)->first()->linkStatus)
        ->toBe(UnusedAccessLink::LINK_NOT_OPENED);
});

test('a known family is reminded at its stored address', function () {
    ($this->linkRequested)('Anne@example.com', now()->subDays(5));
    ($this->linkRequested)('anne@example.com', now()->subDays(2));
    $family = ($this->createFamily)('Anne@example.com');

    $link = app(AccessLinkReminderService::class)->unusedLinks($this->season)->first();
    expect($link->email)->toBe('Anne@example.com');

    app(AccessLinkReminderService::class)->send($this->season, ['anne@example.com']);

    Mail::assertQueued(AccessLinkReminderMail::class, fn (AccessLinkReminderMail $mail) => $mail->hasTo('Anne@example.com'));
    expect(EmailToken::pluck('email')->all())->toBe([$family->email]);
});

test('the consecutive years limit of the listed families is checked without one query per family', function () {
    foreach (range(1, 5) as $index) {
        ($this->linkRequested)("famille{$index}@example.com");
        ($this->createFamily)("famille{$index}@example.com");
    }

    DB::enableQueryLog();
    app(AccessLinkReminderService::class)->unusedLinks($this->season);

    expect(count(DB::getQueryLog()))->toBeLessThan(8);
});

test('the reminder counts the link request in the registration funnel once per registration', function () {
    ($this->linkRequested)('famille@example.com');
    $service = app(AccessLinkReminderService::class);
    $linkRequestedCount = fn () => (int) RegistrationFunnelCounter::where('season_id', $this->season->id)
        ->where('step', RegistrationFunnelCounter::STEP_LINK_REQUESTED)->value('count');

    $service->send($this->season, ['famille@example.com']);
    expect($linkRequestedCount())->toBe(1);

    // Reminded again later while the link is still valid: same registration
    $this->travel(UnusedAccessLink::RECENT_REMINDER_MINUTES + 1)->minutes();
    $service->send($this->season, ['famille@example.com']);
    expect($linkRequestedCount())->toBe(1);

    // Reminded once the link has expired: a new registration
    $this->travel(EmailToken::VALIDITY_DAYS + 1)->days();
    $service->send($this->season, ['famille@example.com']);
    expect($linkRequestedCount())->toBe(2);
});

test('an email just reminded cannot be reminded again for a few minutes', function () {
    ($this->linkRequested)('famille@example.com');
    $service = app(AccessLinkReminderService::class);

    expect($service->send($this->season, ['famille@example.com']))->toBe(1)
        ->and($service->unusedLinks($this->season)->first()->canBeReminded())->toBeFalse()
        ->and($service->send($this->season, ['famille@example.com']))->toBe(0);

    Mail::assertQueuedCount(1);

    $this->travel(UnusedAccessLink::RECENT_REMINDER_MINUTES + 1)->minutes();
    expect($service->send($this->season, ['famille@example.com']))->toBe(1);
});

test('sends a reminder with a 4 days link to the selected emails', function () {
    ($this->linkRequested)('famille@example.com');
    ($this->linkRequested)('autre@example.com');

    Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_ACCESS_LINKS)
        ->assertSee('famille@example.com')
        ->set('selectedEmails', ['famille@example.com'])
        ->call('sendAccessLinkReminders')
        ->assertSee('Relance envoyée à 1 adresse(s)');

    $token = EmailToken::where('email', 'famille@example.com')->first();

    expect($token)->not->toBeNull()
        ->and($token->expires_at->between(now()->addDays(4)->subMinute(), now()->addDays(4)->addMinute()))->toBeTrue();

    Mail::assertQueued(AccessLinkReminderMail::class, fn (AccessLinkReminderMail $mail) => $mail->hasTo('famille@example.com') && $mail->token === $token->token);
    Mail::assertQueuedCount(1);

    expect(SentMailLog::where('purpose', SentMailLog::PURPOSE_ACCESS_LINK_REMINDER)->pluck('recipient_email')->all())
        ->toBe(['famille@example.com']);
});

test('the last reminder date is shown and the email stays listed until it registers', function () {
    ($this->linkRequested)('famille@example.com');

    $component = Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_ACCESS_LINKS)
        ->set('selectedEmails', ['famille@example.com'])
        ->call('sendAccessLinkReminders');

    $link = app(AccessLinkReminderService::class)->unusedLinks($this->season)->first();

    expect($link->lastReminderAt)->not->toBeNull()
        ->and($link->requestCount)->toBe(1);

    $component->assertSee(LocalTime::format($link->lastReminderAt, 'd/m/Y H:i'));
});

test('emails not listed or with an opened link are not reminded', function () {
    ($this->linkRequested)('ouvert@example.com');
    EmailToken::createForEmail('ouvert@example.com')->update(['funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_OPENED]]);
    $openToken = EmailToken::where('email', 'ouvert@example.com')->value('token');

    Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_ACCESS_LINKS)
        ->set('selectedEmails', ['ouvert@example.com', 'jamais-demande@example.com'])
        ->assertSee('0 adresse(s) sélectionnée(s)')
        ->call('sendAccessLinkReminders')
        ->assertSee('Aucune relance envoyée');

    Mail::assertNothingQueued();

    // The open form keeps its token
    expect(EmailToken::where('email', 'ouvert@example.com')->value('token'))->toBe($openToken);
});

test('an email that registered in the meantime is not reminded', function () {
    ($this->linkRequested)('famille@example.com');

    $component = Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_ACCESS_LINKS)
        ->set('selectedEmails', ['famille@example.com']);

    ($this->createRequest)(($this->createFamily)('famille@example.com'), $this->season);

    $component->call('sendAccessLinkReminders')->assertSee('Aucune relance envoyée');

    Mail::assertNothingQueued();
});

test('toggle all selects only the emails that can be reminded', function () {
    ($this->linkRequested)('ouvert@example.com');
    EmailToken::createForEmail('ouvert@example.com')->update(['funnel_steps' => [RegistrationFunnelCounter::STEP_LINK_OPENED]]);
    ($this->linkRequested)('famille@example.com');

    $component = Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_ACCESS_LINKS)
        ->call('toggleAll', Reminders::LIST_ACCESS_LINKS);

    expect($component->get('selectedEmails'))->toBe(['famille@example.com']);
    $component->assertViewHas('allAccessLinksSelected', true);

    $component->call('toggleAll', Reminders::LIST_ACCESS_LINKS);
    expect($component->get('selectedEmails'))->toBe([]);
});

test('no reminder is sent when new families cannot register', function (Closure $block) {
    ($this->linkRequested)('famille@example.com');
    $block->call($this);

    Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_ACCESS_LINKS)
        ->assertSee("Les nouvelles familles ne peuvent pas s'inscrire", false)
        ->set('selectedEmails', ['famille@example.com'])
        ->call('sendAccessLinkReminders');

    Mail::assertNothingQueued();
})->with([
    'registrations blocked' => fn () => Setting::setValue(Setting::REGISTRATION_BLOCKED, '1'),
    'deadline passed' => fn () => $this->season->update(['modification_deadline' => now()->subDay()]),
    'gift limit reached' => function () {
        $this->season->update(['max_gifts' => 1]);
        Child::create([
            'gift_request_id' => ($this->createRequest)(($this->createFamily)('autre@example.com'), $this->season)->id,
            'first_name' => 'Emma',
            'gender' => Child::GENDER_GIRL,
            'birth_year' => 2018,
            'gift' => 'Livre',
            'status' => Child::STATUS_PENDING,
        ]);
    },
]);

test('the reminder mail uses its own customizable texts', function () {
    $mail = new AccessLinkReminderMail('famille@example.com', 'jeton');

    expect($mail->envelope()->subject)->toBe('Rappel : votre demande de cadeau - Sapin Solidaire');
    $mail->assertSeeInHtml('/cadeau/jeton', false)
        ->assertSeeInHtml("nous n'avons pas encore reçu votre demande", false);

    Setting::setValue(CustomText::MAIL_ACCESS_LINK_REMINDER_SUBJECT, 'Relance {site}');
    Setting::setValue(CustomText::MAIL_ACCESS_LINK_REMINDER_INTRO, 'Texte de relance');

    $mail = new AccessLinkReminderMail('famille@example.com', 'jeton');

    expect($mail->envelope()->subject)->toBe('Relance Sapin Solidaire');
    $mail->assertSeeInHtml('Texte de relance', false)
        ->assertDontSeeInHtml(CustomText::default(CustomText::MAIL_ACCESS_LINK_INTRO), false);
});
