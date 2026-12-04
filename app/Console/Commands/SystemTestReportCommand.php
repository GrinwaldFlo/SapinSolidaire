<?php

namespace App\Console\Commands;

use App\SystemTests\Report\SystemTestReport;
use App\SystemTests\SystemTestPaths;
use Illuminate\Console\Command;

class SystemTestReportCommand extends Command
{
    protected $signature = 'system-test:report';

    protected $description = 'Génère à nouveau le rapport HTML du dernier passage des tests système';

    public function handle(SystemTestReport $report): int
    {
        $report->write();

        $this->info('Rapport : '.SystemTestPaths::report());
        $this->info('Copie à partager : '.SystemTestPaths::publishedReport().' ('.rtrim(config('app.url'), '/').'/rapport-tests/)');

        return self::SUCCESS;
    }
}
