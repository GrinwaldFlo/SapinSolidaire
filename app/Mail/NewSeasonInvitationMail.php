<?php

namespace App\Mail;

use App\Services\CustomText;

/**
 * Invitation sent to a family of the previous season to ask for a gift in the new one: same layout as
 * the access link email, with its own customizable texts and the access link (valid 4 days from now).
 */
class NewSeasonInvitationMail extends AccessLinkMail
{
    protected const SUBJECT_TEXT = CustomText::MAIL_NEW_SEASON_SUBJECT;

    protected const INTRO_TEXT = CustomText::MAIL_NEW_SEASON_INTRO;

    protected const CLOSING_TEXT = CustomText::MAIL_NEW_SEASON_CLOSING;

    protected const LINK_ACTION = 'faire votre demande';

    public function __construct(
        string $email,
        string $token,
        public string $familyName,
        public string $seasonName,
    ) {
        parent::__construct($email, $token);
    }

    protected function textReplacements(): array
    {
        return ['famille' => $this->familyName, 'saison' => $this->seasonName];
    }
}
