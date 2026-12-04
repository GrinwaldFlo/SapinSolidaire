<?php

namespace Tests\Browser\System\Support;

use App\Models\Setting;
use App\Services\CustomText;

/**
 * Known settings for the tests (the original settings are restored by the cleanup).
 */
final class TestSettings
{
    public const ALLOWED_CITIES = ['Yverdon-les-Bains', 'Grandson'];

    public const CODE_PREFIX = 'T';

    public const CODE_PADDING = 3;

    public const MAX_CHILD_AGE = 14;

    public const MAX_CONSECUTIVE_YEARS = 3;

    public const REPLY_TO = 'reponse@systemtest.invalid';

    public static function applyBaseline(): void
    {
        $values = [
            Setting::SITE_NAME => 'Sapin Solidaire',
            Setting::ALLOWED_CITIES => implode(', ', self::ALLOWED_CITIES),
            Setting::MAX_CONSECUTIVE_YEARS => self::MAX_CONSECUTIVE_YEARS,
            Setting::MAX_CHILD_AGE => self::MAX_CHILD_AGE,
            Setting::GIFT_SUGGESTIONS => "Peluche\nPuzzle\nLego\nPoupée\nBallon de foot\nVélo",
            Setting::GIFT_RESTRICTIONS => "argent\nbon cadeau\nconsole",
            Setting::GIFTS_WITH_SHOE_SIZE => "chaussure\nbasket",
            Setting::GIFTS_WITH_SIZE => "vélo\ntrottinette",
            Setting::LARGE_GIFTS => 'vélo',
            Setting::INTRODUCTION_TEXT => '',
            Setting::REPLY_TO_EMAIL => self::REPLY_TO,
            Setting::CODE_PREFIX => self::CODE_PREFIX,
            Setting::CODE_FAMILY_PADDING => self::CODE_PADDING,
            Setting::PROOF_OF_HABITATION_ENABLED => '1',
            Setting::FAMILY_FORM_MULTI_STEP_ENABLED => '1',
            Setting::PDF_STYLE => Setting::PDF_STYLE_LABEL,
            Setting::REGISTRATION_BLOCKED => '0',
            Setting::REGISTRATION_BLOCKED_REASON => '',
        ];

        foreach ($values as $key => $value) {
            Setting::setValue($key, $value);
        }

        Setting::setValidationCommentTemplates(['Merci de joindre un justificatif de domicile lisible.']);

        // Default family texts and emails (empty = default text)
        foreach (CustomText::keys() as $key) {
            CustomText::set($key, '');
        }
    }

    public static function set(string $key, mixed $value): void
    {
        Setting::setValue($key, $value);
    }
}
