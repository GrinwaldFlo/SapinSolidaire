<?php

namespace App\Console\Commands;

use App\SystemTests\SystemTestEnvironment;
use Illuminate\Console\Command;

class SystemTestPrepare extends Command
{
    protected $signature = 'system-test:prepare';

    protected $description = 'Prépare la base locale pour les tests système (instantané, saisons écartées, admin de test)';

    public function handle(SystemTestEnvironment $environment): int
    {
        $environment->prepare();

        $this->info('Base préparée pour les tests système. Admin de test : '.config('system_tests.admin.email'));

        return self::SUCCESS;
    }
}
