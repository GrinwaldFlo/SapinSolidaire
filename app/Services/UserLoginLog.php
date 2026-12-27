<?php

namespace App\Services;

use App\Models\AdminActionLog;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Records the logins of the staff (method and IP address) in the admin action log.
 */
class UserLoginLog
{
    public const METHOD_PASSWORD = 'mot de passe';

    public const METHOD_PASSKEY = "clé d'accès";

    public const METHOD_CODE = 'mot de passe et code de double authentification';

    public const METHOD_EMAIL_CODE = 'mot de passe et code reçu par e-mail';

    public const METHOD_TRUSTED_DEVICE = 'mot de passe, appareil de confiance';

    public const METHOD_REMEMBER = 'session mémorisée (« Se souvenir de moi »)';

    public const METHOD_INVITATION = "création du compte depuis l'invitation";

    private const REQUEST_ATTRIBUTE = 'login_method';

    public function __construct(private Request $request) {}

    /**
     * How the user is about to log in: the login itself, later in the same request, does not tell it.
     */
    public function useMethod(string $method): void
    {
        $this->request->attributes->set(self::REQUEST_ATTRIBUTE, $method);
    }

    public function recordLogin(User $user, bool $viaRemember): void
    {
        $method = $viaRemember
            ? self::METHOD_REMEMBER
            : $this->request->attributes->get(self::REQUEST_ATTRIBUTE, self::METHOD_PASSWORD);

        $this->record($user, "Connexion : {$method}");
    }

    /**
     * Session opened with less than the required second factor (password, remember me), then confirmed.
     */
    public function recordConfirmation(User $user): void
    {
        $this->record($user, 'Identité confirmée : '.self::METHOD_PASSKEY);
    }

    private function record(User $user, string $description): void
    {
        AdminActionLog::record(
            AdminActionLog::ACTION_USER_LOGIN,
            "{$description} (IP {$this->request->ip()})",
            user: $user,
        );
    }
}
