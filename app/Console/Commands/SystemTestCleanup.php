<?php

namespace App\Console\Commands;

use App\SystemTests\SystemTestEnvironment;
use Illuminate\Console\Command;

class SystemTestCleanup extends Command
{
    protected $signature = 'system-test:cleanup';

    protected $description = 'Supprime les données des tests système et restaure les paramètres et saisons';

    public function handle(SystemTestEnvironment $environment): int
    {
        $removed = $environment->restore();

        $this->info('Données de test supprimées, paramètres et saisons restaurés.');
        $this->table(['Élément', 'Supprimés'], collect($removed)->map(fn (int $count, string $kind) => [$kind, $count])->values());

        return self::SUCCESS;
    }
}
