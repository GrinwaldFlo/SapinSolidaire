<?php

use App\Models\EmailToken;

test('a new token is valid 4 days', function () {
    $token = EmailToken::createForEmail('famille@example.com');

    expect(EmailToken::VALIDITY_DAYS)->toBe(4)
        ->and($token->expires_at->equalTo(now()->addDays(4)->startOfSecond()))->toBeTrue()
        ->and(EmailToken::findValidToken($token->token)?->id)->toBe($token->id);
});

test('a token is not valid anymore after 4 days', function () {
    $token = EmailToken::createForEmail('famille@example.com');

    $this->travel(4)->days();
    $this->travel(1)->minutes();

    expect(EmailToken::findValidToken($token->token))->toBeNull();
});

test('requesting a link again while the previous one is valid keeps the same link and restarts its 4 days', function () {
    $first = EmailToken::createForEmail('famille@example.com');
    $first->update(['funnel_steps' => ['link_opened']]);

    $this->travel(3)->days();
    $second = EmailToken::createForEmail('famille@example.com');

    expect($second->id)->toBe($first->id)
        ->and($second->token)->toBe($first->token)
        ->and($second->expires_at->equalTo(now()->addDays(4)->startOfSecond()))->toBeTrue()
        ->and($second->fresh()->funnel_steps)->toBe(['link_opened'])
        ->and(EmailToken::where('email', 'famille@example.com')->count())->toBe(1);

    // Still valid 3 days after the second request, i.e. 6 days after the first one
    $this->travel(3)->days();

    expect(EmailToken::findValidToken($first->token)?->id)->toBe($first->id);
});

test('requesting a link after the previous one expired creates a new link', function () {
    $first = EmailToken::createForEmail('famille@example.com');
    $first->update(['funnel_steps' => ['link_opened']]);

    $this->travel(5)->days();
    $second = EmailToken::createForEmail('famille@example.com');

    expect($second->token)->not->toBe($first->token)
        ->and($second->funnel_steps)->toBeNull()
        ->and(EmailToken::where('email', 'famille@example.com')->count())->toBe(1)
        ->and(EmailToken::findValidToken($first->token))->toBeNull();
});

test('the tokens of other emails are left untouched', function () {
    $other = EmailToken::createForEmail('autre@example.com');

    EmailToken::createForEmail('famille@example.com');
    EmailToken::createForEmail('famille@example.com');

    expect(EmailToken::findValidToken($other->token)?->id)->toBe($other->id);
});
