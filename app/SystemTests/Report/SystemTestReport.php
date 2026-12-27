<?php

namespace App\SystemTests\Report;

use App\SystemTests\SystemTestJournal;
use App\SystemTests\SystemTestPaths;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * French HTML report of a system test run (storage/app/system-tests/rapport.html):
 * summary, scenarios and steps with screenshots, requirement coverage and emails sent.
 */
class SystemTestReport
{
    public const REQUIREMENTS_FILE = '_doc/exigences.md';

    public function write(?CarbonInterface $startedAt = null, ?CarbonInterface $finishedAt = null, ?bool $cleaned = null): string
    {
        $scenarios = $this->scenarios();
        $tests = $this->linkTestsToScenarios($this->junitTests(), $scenarios);
        $requirements = $this->requirements($scenarios);

        $html = view('system-tests.report', [
            'generatedAt' => now(),
            'startedAt' => $startedAt,
            'finishedAt' => $finishedAt,
            'cleaned' => $cleaned,
            'environment' => app()->environment(),
            'database' => config('database.connections.'.config('database.default').'.database'),
            'scenarios' => $scenarios,
            'tests' => $tests,
            'requirements' => $requirements,
            'mails' => $this->mails(),
            'summary' => [
                'scenarios' => $scenarios->count(),
                'scenariosPassed' => $scenarios->where('status', SystemTestJournal::STATUS_PASSED)->count(),
                'steps' => $scenarios->sum(fn (array $scenario): int => count($scenario['steps'])),
                'stepsFailed' => $scenarios->sum(fn (array $scenario): int => collect($scenario['steps'])->where('status', SystemTestJournal::STATUS_FAILED)->count()),
                'tests' => $tests->count(),
                'testsPassed' => $tests->where('status', 'passed')->count(),
                'requirements' => $requirements->flatten(1)->count(),
                'requirementsCovered' => $requirements->flatten(1)->where('status', '!=', 'not_covered')->count(),
                'requirementsFailed' => $requirements->flatten(1)->where('status', 'failed')->count(),
            ],
        ])->render();

        file_put_contents(SystemTestPaths::report(), $html);
        $this->publish();

        return SystemTestPaths::report();
    }

    /**
     * Copy the report with its screenshots and emails to the public folder (config system_tests.public_path),
     * replacing the previous copy, so it can be opened at APP_URL/rapport-tests and shared.
     */
    private function publish(): void
    {
        $target = (string) config('system_tests.public_path');

        File::deleteDirectory($target);
        File::ensureDirectoryExists($target);
        File::copy(SystemTestPaths::report(), $target.'/index.html');

        foreach (['screenshots' => SystemTestPaths::screenshots(), 'mails' => SystemTestPaths::mails()] as $folder => $source) {
            if (is_dir($source)) {
                File::copyDirectory($source, $target.'/'.$folder);
            }
        }
    }

    /**
     * Scenarios of the journal with their steps. A scenario without end event was interrupted.
     *
     * @return Collection<string, array<string, mixed>>
     */
    private function scenarios(): Collection
    {
        $scenarios = collect();

        foreach (SystemTestJournal::read() as $event) {
            $id = $event['scenario'] ?? null;

            match ($event['event']) {
                SystemTestJournal::SCENARIO_STARTED => $scenarios->put($id, [
                    'id' => $id,
                    'title' => $event['title'],
                    'description' => $event['description'],
                    'group' => $event['group'],
                    'test' => $event['test'] ?? null,
                    'status' => 'interrupted',
                    'reason' => null,
                    'steps' => [],
                    'duration_ms' => 0,
                ]),
                SystemTestJournal::STEP => $scenarios->has($id) && $scenarios->put($id, array_merge($scenarios[$id], [
                    'steps' => [...$scenarios[$id]['steps'], $event],
                    'duration_ms' => $scenarios[$id]['duration_ms'] + ($event['duration_ms'] ?? 0),
                ])),
                SystemTestJournal::SCENARIO_FINISHED => $scenarios->has($id) && $scenarios->put($id, array_merge($scenarios[$id], [
                    'status' => $event['status'],
                    'reason' => $event['reason'] ?? null,
                ])),
                default => null,
            };
        }

        return $scenarios;
    }

    /**
     * Tests of the JUnit log (also lists a test failing before its first step).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function junitTests(): Collection
    {
        if (! is_file(SystemTestPaths::junit())) {
            return collect();
        }

        $xml = simplexml_load_file(SystemTestPaths::junit());

        if ($xml === false) {
            return collect();
        }

        return collect($xml->xpath('//testcase') ?: [])->map(function (\SimpleXMLElement $case): array {
            $failure = $case->failure ?? $case->error ?? null;

            $name = str_replace('__pest_evaluable_', '', (string) $case['name']);

            return [
                'name' => $name,
                // Pest prefixes the description of it() tests with "it "
                'label' => preg_replace('/^it\s+/u', '', $name),
                // JUnit file attribute is "path::test name": keep the path only
                'file' => Str::before(str_replace(base_path().'/', '', (string) $case['file']), '::'),
                'time' => (float) $case['time'],
                'status' => $failure !== null && $failure->count() > 0 ? 'failed' : (isset($case->skipped) ? 'skipped' : 'passed'),
                'message' => $failure !== null ? trim((string) $failure) : null,
            ];
        });
    }

    /**
     * Add to each test the id of the scenario it ran (anchor of its details), when known.
     *
     * @param  Collection<int, array<string, mixed>>  $tests
     * @param  Collection<string, array<string, mixed>>  $scenarios
     * @return Collection<int, array<string, mixed>>
     */
    private function linkTestsToScenarios(Collection $tests, Collection $scenarios): Collection
    {
        $scenarioIds = $scenarios->whereNotNull('test')->pluck('id', 'test');

        return $tests->map(fn (array $test): array => [...$test, 'scenario' => $scenarioIds[$test['name']] ?? null]);
    }

    /**
     * Requirements of _doc/exigences.md grouped by section, with the steps covering them.
     * A requirement row is a table row starting with its id: | EXI-XXX-00 | text |
     *
     * @param  Collection<string, array<string, mixed>>  $scenarios
     * @return Collection<string, Collection<int, array<string, mixed>>>
     */
    private function requirements(Collection $scenarios): Collection
    {
        $path = base_path(self::REQUIREMENTS_FILE);
        $coverage = $this->coverage($scenarios);
        $sections = collect();
        $section = 'Exigences';

        foreach (is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
            if (preg_match('/^##\s+(.+)$/u', $line, $heading)) {
                $section = trim($heading[1]);

                continue;
            }

            if (! preg_match('/^\|\s*(EXI-[A-Z]+-\d+)\s*\|\s*(.+?)\s*\|\s*$/u', $line, $row)) {
                continue;
            }

            $steps = $coverage[$row[1]] ?? [];
            $status = match (true) {
                $steps === [] => 'not_covered',
                collect($steps)->contains('status', SystemTestJournal::STATUS_FAILED) => 'failed',
                default => 'passed',
            };

            $sections[$section] = ($sections[$section] ?? collect())->push([
                'id' => $row[1],
                'text' => $row[2],
                'steps' => $steps,
                'status' => $status,
            ]);
        }

        return $sections;
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $scenarios
     * @return array<string, array<int, array<string, mixed>>> requirement id => steps
     */
    private function coverage(Collection $scenarios): array
    {
        $coverage = [];

        foreach ($scenarios as $scenario) {
            foreach ($scenario['steps'] as $step) {
                foreach ($step['requirements'] ?? [] as $requirement) {
                    $coverage[$requirement][] = [
                        'scenario' => $scenario['id'],
                        'number' => $step['number'],
                        'title' => $step['title'],
                        'status' => $step['status'],
                    ];
                }
            }
        }

        return $coverage;
    }

    /**
     * Emails written by the "file" mailer during the run.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function mails(): Collection
    {
        return collect(glob(SystemTestPaths::mails().'/*.json') ?: [])
            ->sort()
            ->map(function (string $file): array {
                $mail = json_decode((string) file_get_contents($file), true) ?: [];

                return [
                    'sent_at' => isset($mail['sent_at']) ? Carbon::parse($mail['sent_at'])->setTimezone(config('app.local_timezone', 'Europe/Zurich')) : null,
                    'to' => implode(', ', $mail['to'] ?? []),
                    'subject' => $mail['subject'] ?? '',
                    'text' => $mail['text'] ?? '',
                    'eml' => 'mails/'.($mail['eml_file'] ?? ''),
                ];
            })
            ->values();
    }
}
