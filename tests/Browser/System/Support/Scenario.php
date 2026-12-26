<?php

namespace Tests\Browser\System\Support;

use App\SystemTests\SystemTestJournal;
use Closure;
use Throwable;

/**
 * A system test scenario written to the run journal: its steps (with the requirements
 * they cover), their result, notes and screenshots, used by the HTML report.
 */
final class Scenario
{
    private static ?self $current = null;

    private ?BrowserSession $browser = null;

    private int $stepNumber = 0;

    /** @var array<int, string> */
    private array $notes = [];

    private bool $finished = false;

    private function __construct(public readonly string $id, public readonly string $title)
    {
        //
    }

    /**
     * @param  string  $id  Short identifier, e.g. "NOM-01"
     */
    public static function start(string $id, string $title, string $description, string $group): self
    {
        self::$current?->fail('Scénario suivant démarré avant la fin de celui-ci.');

        self::$current = new self($id, $title);

        SystemTestJournal::record(SystemTestJournal::SCENARIO_STARTED, [
            'scenario' => $id,
            'title' => $title,
            'description' => $description,
            'group' => $group,
            // Name of the Pest test in the JUnit log: links the report's test list to the scenario
            'test' => test()->getPrintableTestCaseMethodName(),
        ]);

        return self::$current;
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    /**
     * Browser tab shown on the screenshots of the next steps.
     */
    public function useBrowser(BrowserSession $browser): void
    {
        $this->browser = $browser;
    }

    /**
     * Run one step of the scenario. A failing step is recorded with a screenshot, then the test fails.
     *
     * @param  array<int, string>  $requirements  Requirement ids covered (see _doc/exigences.md)
     * @param  bool  $screenshot  False when the page shows real people of the local database: the report is shared
     */
    public function step(string $title, array $requirements, Closure $callback, bool $screenshot = true): mixed
    {
        $number = ++$this->stepNumber;
        $this->notes = [];
        $startedAt = microtime(true);

        try {
            $result = $callback();
            $this->browser?->assertNothingBlocked();
        } catch (Throwable $exception) {
            $this->recordStep($number, $title, $requirements, $startedAt, SystemTestJournal::STATUS_FAILED, $exception->getMessage(), $screenshot);
            $this->fail("Échec à l'étape {$number} : {$title}");

            throw $exception;
        }

        $this->recordStep($number, $title, $requirements, $startedAt, SystemTestJournal::STATUS_PASSED, screenshot: $screenshot);

        return $result;
    }

    /**
     * Information shown under the current step in the report (e.g. a number given by the application).
     */
    public function note(string $note): void
    {
        $this->notes[] = $note;
    }

    public function finish(): void
    {
        $this->close(SystemTestJournal::STATUS_PASSED);
    }

    private function fail(string $reason): void
    {
        $this->close(SystemTestJournal::STATUS_FAILED, $reason);
    }

    private function close(string $status, ?string $reason = null): void
    {
        if ($this->finished) {
            return;
        }

        $this->finished = true;
        SystemTestJournal::record(SystemTestJournal::SCENARIO_FINISHED, [
            'scenario' => $this->id,
            'status' => $status,
            'reason' => $reason,
        ]);

        if (self::$current === $this) {
            self::$current = null;
        }
    }

    /**
     * @param  array<int, string>  $requirements
     */
    private function recordStep(int $number, string $title, array $requirements, float $startedAt, string $status, ?string $error = null, bool $screenshot = true): void
    {
        SystemTestJournal::record(SystemTestJournal::STEP, [
            'scenario' => $this->id,
            'number' => $number,
            'title' => $title,
            'requirements' => $requirements,
            'status' => $status,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'error' => $error,
            'notes' => $this->notes,
            'screenshot' => $screenshot ? $this->takeScreenshot("{$this->id}-{$number}") : null,
        ]);
    }

    private function takeScreenshot(string $name): ?string
    {
        if ($this->browser === null) {
            return null;
        }

        try {
            return $this->browser->screenshot($name);
        } catch (Throwable) {
            return null;
        }
    }
}
