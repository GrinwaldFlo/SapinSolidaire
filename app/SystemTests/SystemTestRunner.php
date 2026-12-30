<?php

namespace App\SystemTests;

use Closure;
use Dotenv\Dotenv;
use Symfony\Component\Process\Process;

/**
 * Runs the Pest browser suites of phpunit.system.xml (tests, illustrated guide) in their own process.
 */
class SystemTestRunner
{
    public const SUITE_TESTS = 'System';

    public const SUITE_GUIDE = 'Guide';

    public function buildAssets(): bool
    {
        return (new Process(['npm', 'run', 'build'], base_path(), timeout: null))->run() === 0;
    }

    /**
     * @param  Closure(string): void  $output  Receives the output of Pest as it comes
     * @param  array<string, string>  $environment  Variables added for the Pest process
     * @return int Exit code
     */
    public function pest(string $suite, Closure $output, ?string $filter = null, bool $headed = false, array $environment = []): int
    {
        $command = [
            PHP_BINARY, base_path('vendor/bin/pest'),
            '-c', base_path('phpunit.system.xml'),
            '--testsuite', $suite,
            '--log-junit', SystemTestPaths::junit(),
            ...($filter ? ['--filter', $filter] : []),
            ...($headed ? ['--headed'] : []),
        ];

        $process = new Process($command, base_path(), [...$this->withoutLoadedDotenv(), ...$environment], timeout: null);

        return $process->run(fn (string $type, string $text) => $output($text));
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
}
