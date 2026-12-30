<?php

namespace Tests\Browser\System\Support;

use App\SystemTests\SystemTestPaths;
use Pest\Browser\Playwright\Playwright;
use Pest\Browser\Support\Screenshot;
use PHPUnit\Framework\ExpectationFailedException;

/**
 * One browser tab (own cookies) driven by a test, with waits suited to Livewire.
 *
 * The application is served by the test process itself: never sleep in PHP while waiting,
 * the waits run in the browser (script()) so the server keeps answering.
 */
final class BrowserSession
{
    private const TIMEOUT_MS = 20000;

    /**
     * Extra time left to a script after its own deadline, so that it returns its result instead of being cut off by Playwright.
     */
    private const SCRIPT_MARGIN_MS = 10000;

    /**
     * Counts the fetch requests in progress (Livewire updates) to know when the page is settled.
     */
    private const FETCH_TRACKER = <<<'JS'
        () => {
            if (window.__systemTestFetchTracker) return;
            window.__systemTestFetchTracker = true;
            window.__systemTestInFlight = 0;
            const originalFetch = window.fetch;
            window.fetch = (...args) => {
                window.__systemTestInFlight++;
                return originalFetch(...args).finally(() => window.__systemTestInFlight--);
            };
        }
    JS;

    private static int $screenshotCounter = 0;

    private function __construct(public readonly mixed $page)
    {
        //
    }

    /**
     * Open a new browser tab with its own session (cookies) on the given path.
     */
    public static function open(string $path): self
    {
        $session = new self(visit($path)->withLocale('fr-FR'));
        $session->trackFetches();
        Scenario::current()?->useBrowser($session);

        return $session;
    }

    /**
     * Go to another page in the same tab (same session).
     */
    public function go(string $path): self
    {
        $this->assertNothingBlocked();
        $this->page->navigate($path);
        $this->trackFetches();
        Scenario::current()?->useBrowser($this);

        return $this;
    }

    /**
     * CSS selector of the field bound to a Livewire property, e.g. model('name') or model('gift', 'live').
     */
    public static function model(string $property, string $modifiers = ''): string
    {
        $attribute = 'wire\\:model'.($modifiers !== '' ? '\\.'.str_replace('.', '\\.', $modifiers) : '');

        return "[{$attribute}=\"{$property}\"]";
    }

    /**
     * Visible button whose accessible name contains the given label (hidden duplicates, e.g. mobile panels, are ignored).
     */
    public static function button(string $label): string
    {
        return 'internal:role=button[name="'.addslashes($label).'"i]';
    }

    public function fill(string $selector, string|int $value): self
    {
        $this->page->fill($selector, (string) $value);
        $this->script('() => document.activeElement && document.activeElement.blur()');

        return $this->settle();
    }

    public function select(string $selector, string $value): self
    {
        $this->page->select($selector, $value);

        return $this->settle();
    }

    /**
     * Upload a file into the Livewire file field matching the selector (wire:model of the input).
     *
     * Pest cannot do a real upload here: attach() sends a local path refused by the Playwright server,
     * and its in-process HTTP server drops multipart files. The file is therefore stored through the
     * test-only route of SystemTestCase (same storage and signature as Livewire's upload controller),
     * then given to the component with _finishUpload, exactly as Livewire does after an upload.
     * Only the multipart HTTP transfer itself is not exercised.
     */
    public function attach(string $selector, string $path): self
    {
        $this->script(<<<'JS'
            async ([selector, route, name, type, content]) => {
                const input = document.querySelector(selector);
                const property = input.getAttribute('wire:model');
                const component = window.Livewire.find(input.closest('[wire\\:id]').getAttribute('wire:id'));
                const response = await fetch(route, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ name, type, content }),
                });
                const { path } = await response.json();
                await component.call('_finishUpload', property, [path], false);
            }
        JS, [$selector, SystemTestCase::UPLOAD_ROUTE, basename($path), mime_content_type($path) ?: 'application/octet-stream', base64_encode((string) file_get_contents($path))]);

        return $this->settle(300);
    }

    public function check(string $selector): self
    {
        $this->page->check($selector);

        return $this->settle();
    }

    /**
     * Click an element: a selector (#id, [attr], internal:...) or a visible text.
     */
    public function click(string $selectorOrText): self
    {
        $this->page->click($selectorOrText);

        return $this->settle();
    }

    public function clickButton(string $label): self
    {
        return $this->click(self::button($label));
    }

    /**
     * Click a button protected by a confirmation dialog (wire:confirm / confirm()), accepting it.
     */
    public function clickAndConfirm(string $label): self
    {
        $this->script('() => { window.confirm = () => true; }');

        return $this->clickButton($label);
    }

    /**
     * Wait until the visible text of the page contains the given text.
     */
    public function see(string $text, int $timeoutMs = self::TIMEOUT_MS): self
    {
        $found = $this->script(<<<'JS'
            async ([text, timeout]) => {
                const normalize = (value) => value.replace(/\s+/g, ' ').trim();
                const expected = normalize(text);
                const deadline = Date.now() + timeout;
                while (Date.now() < deadline) {
                    if (normalize(document.body.innerText).includes(expected)) return true;
                    await new Promise((resolve) => setTimeout(resolve, 100));
                }
                return false;
            }
        JS, [$text, $timeoutMs], $timeoutMs);

        if ($found !== true) {
            throw new ExpectationFailedException(sprintf(
                "Texte attendu introuvable sur la page %s : « %s »\nTexte visible : %s",
                $this->url(),
                $text,
                mb_substr($this->visibleText(), 0, 1500)
            ));
        }

        expect($found)->toBeTrue();

        return $this;
    }

    /**
     * Check, once the page is settled, that the visible text does not contain the given text.
     */
    public function dontSee(string $text): self
    {
        $this->settle();
        $normalized = preg_replace('/\s+/u', ' ', $this->visibleText());

        if (str_contains((string) $normalized, preg_replace('/\s+/u', ' ', $text))) {
            throw new ExpectationFailedException(sprintf('Texte inattendu présent sur la page %s : « %s »', $this->url(), $text));
        }

        expect(true)->toBeTrue();

        return $this;
    }

    /**
     * Wait for the Livewire requests in progress (and debounced inputs) to finish.
     */
    public function settle(int $minimumMs = 150): self
    {
        $this->trackFetches();
        $this->script(<<<'JS'
            async ([minimum, timeout]) => {
                await new Promise((resolve) => setTimeout(resolve, minimum));
                const deadline = Date.now() + timeout;
                let idleChecks = 0;
                while (Date.now() < deadline && idleChecks < 3) {
                    idleChecks = (window.__systemTestInFlight || 0) === 0 ? idleChecks + 1 : 0;
                    await new Promise((resolve) => setTimeout(resolve, 50));
                }
            }
        JS, [$minimumMs, self::TIMEOUT_MS]);

        return $this;
    }

    public function visibleText(): string
    {
        return (string) $this->script('() => document.body.innerText');
    }

    public function url(): string
    {
        return (string) $this->script('() => window.location.href');
    }

    /**
     * Run a JavaScript function in the page.
     *
     * Playwright stops a script at the Pest browser timeout, even when the script itself waits longer
     * (e.g. the duplicate scan): the timeout is raised above the script's own deadline while it runs.
     *
     * @param  int  $timeoutMs  Longest time the script waits by itself
     */
    public function script(string $function, mixed $argument = null, int $timeoutMs = self::TIMEOUT_MS): mixed
    {
        $previousTimeout = Playwright::timeout();
        Playwright::setTimeout($timeoutMs + self::SCRIPT_MARGIN_MS);

        try {
            return $this->page->script($argument === null ? $function : '('.$function.')('.json_encode($argument, JSON_UNESCAPED_UNICODE).')');
        } finally {
            Playwright::setTimeout($previousTimeout);
        }
    }

    /**
     * Screenshot stored with the run (full page, or only the element matching the selector);
     * returns its path relative to the run folder.
     */
    public function screenshot(string $name, ?string $selector = null): string
    {
        $filename = sprintf('%03d-%s', ++self::$screenshotCounter, preg_replace('/[^a-z0-9-]+/i', '-', $name));

        if ($selector === null) {
            $this->page->screenshot(true, $filename);
        } else {
            $this->page->screenshotElement($selector, $filename);
        }

        $source = Screenshot::path($filename);
        $target = SystemTestPaths::screenshots(basename($source));

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }

        rename($source, $target);

        return 'screenshots/'.basename($target);
    }

    /**
     * The Content-Security-Policy must not block anything the application uses.
     */
    public function assertNothingBlocked(): void
    {
        expect($this->blockedByPolicy())->toBe([], 'Bloqué par la Content-Security-Policy');
    }

    /**
     * What the Content-Security-Policy blocked on the current page since it was loaded.
     *
     * @return array<int, string>
     */
    public function blockedByPolicy(): array
    {
        return (array) $this->script(<<<'JS'
            () => {
                const observer = new ReportingObserver(() => {}, { types: ['csp-violation'], buffered: true });
                observer.observe();
                const reports = observer.takeRecords();
                observer.disconnect();
                return reports.map(({ body }) => `${body.effectiveDirective} : ${body.blockedURL} ${body.sample || ''} (${location.pathname})`);
            }
        JS);
    }

    private function trackFetches(): void
    {
        $this->page->script(self::FETCH_TRACKER);
    }
}
