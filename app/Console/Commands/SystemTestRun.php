<?php

namespace App\Console\Commands;

use App\SystemTests\Report\SystemTestReport;
use App\SystemTests\SystemTestEnvironment;
use App\SystemTests\SystemTestGuard;
use App\SystemTests\SystemTestPaths;
use App\SystemTests\SystemTestRunner;
use Illuminate\Console\Command;

/**
 * Full system test run: prepare the database, run the browser tests, clean up, write the report.
 */
class SystemTestRun extends Command
{
    protected $signature = 'system-test:run
        {--filter= : Ne lancer que les tests dont le nom correspond}
        {--headed : Afficher le navigateur pendant les tests}
        {--keep : Garder les données de test (pas de nettoyage, à faire ensuite avec system-test:cleanup)}
        {--no-build : Ne pas compiler les assets (npm run build)}';

    protected $description = 'Lance les tests système (navigateur) sur la base locale et génère le rapport HTML';

    public function handle(SystemTestEnvironment $environment, SystemTestReport $report, SystemTestRunner $runner): int
    {
        SystemTestGuard::ensureAllowed();

        if (! $this->option('no-build') && ! is_file(public_path('hot'))) {
            $this->components->task('Compilation des assets', fn () => $runner->buildAssets());
        }

        $this->components->task('Préparation de la base', fn () => $environment->prepare());

        $startedAt = now();
        $exitCode = $runner->pest(
            SystemTestRunner::SUITE_TESTS,
            $this->output->write(...),
            $this->option('filter'),
            (bool) $this->option('headed')
        );
        $finishedAt = now();

        if ($this->option('keep')) {
            $this->warn('Données de test conservées : lancez "php artisan system-test:cleanup" pour nettoyer.');
        } else {
            $this->components->task('Nettoyage et restauration', fn () => $environment->restore());
        }

        $report->write($startedAt, $finishedAt, ! $this->option('keep'));
        $this->info('Rapport : '.SystemTestPaths::report());
        $this->info('Copie à partager : '.SystemTestPaths::publishedReport().' ('.rtrim(config('app.url'), '/').'/rapport-tests/)');

        return $exitCode === 0 ? self::SUCCESS : self::FAILURE;
    }
}
