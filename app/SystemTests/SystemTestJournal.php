<?php

namespace App\SystemTests;

/**
 * Journal of a system test run: one JSON line per event, written by the tests
 * (scenario started / step done / scenario finished) and read by the report,
 * or by the guide (chapter / step) and read by the illustrated guide.
 */
final class SystemTestJournal
{
    public const SCENARIO_STARTED = 'scenario_started';

    public const STEP = 'step';

    public const SCENARIO_FINISHED = 'scenario_finished';

    public const GUIDE_CHAPTER = 'guide_chapter';

    public const GUIDE_STEP = 'guide_step';

    public const STATUS_PASSED = 'passed';

    public const STATUS_FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $data
     */
    public static function record(string $event, array $data): void
    {
        $path = SystemTestPaths::journal();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents(
            $path,
            json_encode(['event' => $event, 'at' => now()->toIso8601String(), ...$data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function read(): array
    {
        $path = SystemTestPaths::journal();

        if (! is_file($path)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (string $line): ?array => json_decode($line, true),
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
        )));
    }
}
