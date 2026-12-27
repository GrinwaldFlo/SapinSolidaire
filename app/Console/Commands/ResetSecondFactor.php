<?php

namespace App\Console\Commands;

use App\Models\AdminActionLog;
use App\Models\User;
use App\Services\TrustedDevices;
use App\Services\UserSessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lost device: the user logs in with the password, then has to add a new passkey or 2FA.
 */
class ResetSecondFactor extends Command
{
    protected $signature = 'users:reset-second-factor {email}';

    protected $description = 'Supprime les clés d\'accès et la 2FA d\'un utilisateur ayant perdu son appareil';

    public function handle(UserSessions $sessions, TrustedDevices $trustedDevices): int
    {
        $user = User::whereRaw('LOWER(email) = ?', [Str::lower(trim((string) $this->argument('email')))])->first();

        if (! $user) {
            $this->error('Aucun utilisateur avec cette adresse.');

            return Command::FAILURE;
        }

        $this->warn('Vérifiez l\'identité de la personne : son mot de passe suffira ensuite pour se connecter et ajouter un nouvel appareil.');

        if (! $this->confirm("Supprimer les clés d'accès et la 2FA de {$user->name} ({$user->email}) ?")) {
            return Command::FAILURE;
        }

        DB::transaction(function () use ($user, $sessions, $trustedDevices): void {
            $user->passkeys()->delete();
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'email_code_confirmed_at' => null,
            ])->save();
            $trustedDevices->forgetAll($user);

            // The lost device may still be logged in
            $sessions->revokeAll($user);

            AdminActionLog::record(AdminActionLog::ACTION_SECOND_FACTOR_RESET, "Clés d'accès et 2FA supprimées (commande serveur) : {$user->email}");
        });

        $this->info('Fait. La personne est déconnectée de tous ses appareils et devra ajouter une clé d\'accès ou la 2FA à sa prochaine connexion.');

        return Command::SUCCESS;
    }
}
