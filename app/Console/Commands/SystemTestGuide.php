<?php

namespace App\Console\Commands;

use App\SystemTests\Report\IllustratedGuide;
use App\SystemTests\SystemTestEnvironment;
use App\SystemTests\SystemTestGuard;
use App\SystemTests\SystemTestPaths;
use App\SystemTests\SystemTestRunner;
use Illuminate\Console\Command;

/**
 * Illustrated guide of the application: a whole season played in the browser (tests/Browser/Guide) with the
 * tools of the system tests, each step explained with its screenshot. The last test report is not touched.
 */
class SystemTestGuide extends Command
{
    private const RUN_FOLDER = 'guide';

    protected $signature = 'system-test:guide
        {--headed : Afficher le navigateur}
        {--no-build : Ne pas compiler les assets (npm run build)}';

    protected $description = 'Génère le guide illustré (une saison complète, étape par étape, avec captures d\'écran)';

    public function handle(SystemTestEnvironment $environment, SystemTestRunner $runner, IllustratedGuide $guide): int
    {
        SystemTestGuard::ensureAllowed();

        // Own folder for the journal, screenshots and mails, here and in the Pest process
        $mails = SystemTestPaths::base(self::RUN_FOLDER.'/mails');
        config(['system_tests.run_folder' => self::RUN_FOLDER, 'mail.mailers.file.path' => $mails]);

        if (! $this->option('no-build') && ! is_file(public_path('hot'))) {
            $this->components->task('Compilation des assets', fn () => $runner->buildAssets());
        }

        $this->components->task('Préparation de la base', fn () => $environment->prepare());

        try {
            $exitCode = $runner->pest(SystemTestRunner::SUITE_GUIDE, $this->output->write(...), headed: (bool) $this->option('headed'), environment: [
                'SYSTEM_TESTS_RUN_FOLDER' => self::RUN_FOLDER,
                'MAIL_FILE_PATH' => $mails,
            ]);
        } finally {
            $this->components->task('Nettoyage et restauration', fn () => $environment->restore());
        }

        if ($exitCode !== 0) {
            $this->error('Le parcours a échoué : le guide précédent est conservé.');

            return self::FAILURE;
        }

        $this->info('Guide : '.$guide->write().' ('.rtrim(config('app.url'), '/').'/guide/index.html)');

        return self::SUCCESS;
    }
}
