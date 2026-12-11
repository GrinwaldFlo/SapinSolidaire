<?php

use App\Livewire\Admin\SentMailsLog;
use App\Models\Family;
use App\Models\SentMailLog;
use Livewire\Livewire;

function sentMailLogFor(string $email): SentMailLog
{
    return SentMailLog::create([
        'recipient_email' => $email,
        'purpose' => SentMailLog::PURPOSE_ACCESS_LINK,
        'mailable_class' => 'App\\Mail\\AccessLinkMail',
    ]);
}

function sentMailLogFamily(string $firstName, string $lastName, string $email): Family
{
    return Family::create([
        'email' => $email,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'street_name' => 'Rue Centrale',
        'house_no' => '8',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '0791234567',
    ]);
}

test('email filter limits displayed mails', function () {
    sentMailLogFor('alice@example.com');
    sentMailLogFor('bob@example.com');

    Livewire::test(SentMailsLog::class)
        ->set('emailSearch', 'alice')
        ->assertSee('alice@example.com')
        ->assertDontSee('bob@example.com');
});

test('family filter shows the mails sent to the family email', function () {
    sentMailLogFamily('Marie', 'Dupont', 'Marie.Dupont@example.com');
    sentMailLogFamily('Jean', 'Martin', 'jean.martin@example.com');
    sentMailLogFor('marie.dupont@example.com');
    sentMailLogFor('jean.martin@example.com');
    sentMailLogFor('inconnu@example.com');

    Livewire::test(SentMailsLog::class)
        ->set('familySearch', 'dupont')
        ->assertSee('marie.dupont@example.com')
        ->assertDontSee('jean.martin@example.com')
        ->assertDontSee('inconnu@example.com');
});

test('family filter requires every word to match the first or last name', function () {
    sentMailLogFamily('Marie', 'Dupont', 'marie.dupont@example.com');
    sentMailLogFamily('Paul', 'Dupont', 'paul.dupont@example.com');
    sentMailLogFor('marie.dupont@example.com');
    sentMailLogFor('paul.dupont@example.com');

    Livewire::test(SentMailsLog::class)
        ->set('familySearch', 'Dupont Marie')
        ->assertSee('marie.dupont@example.com')
        ->assertDontSee('paul.dupont@example.com');
});

test('a filter without match shows the empty filter message', function () {
    sentMailLogFor('alice@example.com');

    Livewire::test(SentMailsLog::class)
        ->set('familySearch', 'Personne')
        ->assertDontSee('alice@example.com')
        ->assertSee('Aucun e-mail ne correspond aux filtres.');
});
