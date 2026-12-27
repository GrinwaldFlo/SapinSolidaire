<?php

namespace App\Console\Commands;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\AdminActionLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * First admin of a new installation. The other accounts are invited from the UserManagement page.
 */
class CreateAdminUser extends Command
{
    use PasswordValidationRules, ProfileValidationRules;

    protected $signature = 'users:create-admin';

    protected $description = 'Crée le premier administrateur (refusé s\'il en existe déjà un)';

    public function handle(): int
    {
        if (User::admins()->exists()) {
            $this->error('Un administrateur existe déjà : il peut inviter les autres depuis la page Utilisateurs.');

            return Command::FAILURE;
        }

        // Asked, never given as an argument: the password would stay in the shell history
        $input = [
            'name' => $this->ask('Nom'),
            'email' => Str::lower(trim((string) $this->ask('Adresse e-mail'))),
            'password' => $this->secret('Mot de passe'),
            'password_confirmation' => $this->secret('Confirmer le mot de passe'),
        ];

        $validator = Validator::make($input, [...$this->profileRules(), 'password' => $this->passwordRules()]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return Command::FAILURE;
        }

        DB::transaction(function () use ($input): void {
            Role::firstOrCreate(['name' => Role::ADMIN]);

            $user = new User(collect($input)->only(['name', 'email', 'password'])->all());
            $user->email_verified_at = now();
            $user->save();
            $user->assignRole(Role::ADMIN);

            AdminActionLog::record(
                AdminActionLog::ACTION_USER_ROLES_CHANGED,
                "Premier administrateur créé (commande serveur) : {$user->name} ({$user->email})",
            );
        });

        $this->info("Administrateur {$input['email']} créé.");

        return Command::SUCCESS;
    }
}
