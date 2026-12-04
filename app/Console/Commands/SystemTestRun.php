<?php

namespace App\Console\Commands;

use App\SystemTests\Report\SystemTestReport;
use App\SystemTests\SystemTestEnvironment;
use App\SystemTests\SystemTestGuard;
use App\SystemTests\SystemTestPaths;
use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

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

    public function handle(SystemTestEnvironment $environment, SystemTestReport $report): int
    {
        SystemTestGuard::ensureAllowed();

        if (! $this->option('no-build') && ! is_file(public_path('hot'))) {
            $this->components->task('Compilation des assets', fn () => $this->runProcess(['npm', 'run', 'build'], quiet: true) === 0);
        }

        $this->components->task('Préparation de la base', fn () => $environment->prepare());

        $startedAt = now();
        $exitCode = $this->runProcess($this->pestCommand(), environment: $this->withoutLoadedDotenv());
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

    /**
     * @return array<int, string>
     */
    private function pestCommand(): array
    {
        $command = [PHP_BINARY, base_path('vendor/bin/pest'), '-c', base_path('phpunit.system.xml'), '--log-junit', SystemTestPaths::junit()];

        if ($filter = $this->option('filter')) {
            array_push($command, '--filter', $filter);
        }

        if ($this->option('headed')) {
            $command[] = '--headed';
        }

        return $command;
    }

    /**
     * Variables loaded from .env by this artisan process, removed for the Pest process: inherited,
     * they would win over the overrides of phpunit.system.xml (Laravel reads $_SERVER first),
     * e.g. MAIL_MAILER=smtp would really send the test emails.
     *
     * @return array<string, false>
     */
    private function withoutLoadedDotenv(): array
    {
        $variables = Dotenv::parse((string) file_get_contents(base_path('.env')));

        return array_fill_keys(array_keys($variables), false);
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string|false>  $environment  false removes an inherited variable
     */
    private function runProcess(array $command, bool $quiet = false, array $environment = []): int
    {
        $process = new Process($command, base_path(), $environment, timeout: null);

        return $process->run(function (string $type, string $output) use ($quiet): void {
            if (! $quiet) {
                $this->output->write($output);
            }
        });
    }
}
